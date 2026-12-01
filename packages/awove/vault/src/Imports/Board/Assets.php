<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Installation;
use Awove\Vault\Access;
use Awove\Vault\AuditLog;
use Awove\Vault\Files;
use Awove\Vault\Imports\TransferStorage;
use Awove\Vault\Models\Attachment;
use Awove\Vault\Models\BoardAssetTransfer;
use Awove\Vault\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Typed Board asset lifecycle; the immutable thread never masquerades as an Item/file column. */
final class Assets
{
    public const TARGET_TYPE = 'vault.board-file';

    public const ROLE = 'protected-board-asset';

    public function __construct(private Context $context, private Notes $notes, private Ledger $ledger, private Files $files, private TransferStorage $storage, private Source $source) {}

    public function retain(Request $request, Plan $plan, array $thread, array $asset): array
    {
        abort_unless(DB::transactionLevel() === 0, 409);
        $this->context->actor($request, true);
        abort_unless(Access::has($request->user(), 'files.upload'), 403);
        $dto = $plan->source($thread);
        $this->context->require($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $dto);
        $transfer = DB::transaction(function () use ($request, $plan, $thread, $asset, $dto): BoardAssetTransfer {
            $this->context->require($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $dto, true);
            abort_unless(Access::has($request->user(), 'files.upload'), 403);
            $prior = BoardAssetTransfer::where('request_key', $asset['request_key'])->first();
            if ($prior) {
                abort_unless($prior->plan_hash === $plan->hash && $prior->installation_id === Installation::manifest()['id'], 409);

                return $prior;
            }
            abort_if(BoardAssetTransfer::where('installation_id', Installation::manifest()['id'])->where('plan_hash', $plan->hash)->whereIn('state', ['pending', 'reserved', 'cleaned'])->exists(), 409);
            $original = $this->notes->entry($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $dto->data);
            abort_unless(BoardDiscussionOriginals::hasAsset($original['originals'], $thread['metadata']['id'], $asset['reply_id'], $asset['asset_id']), 409);
            $map = Mapping::where('boundary', $plan->data['boundary'])->where('provider', 'monday')->where('source_account', $plan->data['account_id'])->where(Notes::source($dto))->lockForUpdate()->firstOrFail();
            abort_unless($map->state === 'verified' && $map->target_type === Notes::TARGET_TYPE, 409);
            $item = Item::lockForUpdate()->findOrFail($map->target_id);
            $id = (string) Str::uuid();

            $row = BoardAssetTransfer::create(['id' => $id, 'request_key' => $asset['request_key'], 'installation_id' => Installation::manifest()['id'], 'plan_hash' => $plan->hash,
                'thread_mapping_id' => $map->id, 'board_id' => $plan->data['board_id'], 'post_id' => $thread['metadata']['id'], 'reply_id' => $asset['reply_id'],
                'asset_id' => $asset['asset_id'], 'source_index' => $asset['source_index'], 'occurrence_key' => Plan::occurrence($plan->data['board_id'], $thread['metadata']['id'], $asset),
                'actor_id' => $request->user()->id, 'item_id' => $item->id, 'item_version' => $item->version, 'file_id' => (string) Str::uuid(),
                'private_path' => $this->storage->path($id), 'storage_boundary' => $this->storage->boundary(), 'state' => 'pending']);
            $this->guard($request, $row, true);

            return $row;
        });
        $this->guard($request, $transfer);
        if ($transfer->state === 'committed') {
            $this->verify($request, $transfer);

            return ['state' => 'verified', 'replayed' => true];
        }
        if ($transfer->state !== 'pending') {
            return ['state' => 'reconciliation-required', 'replayed' => false];
        }
        abort_unless($transfer->actor_id === $request->user()->id, 409);
        $read = $this->source->asset($request, $plan, $thread, $asset, fn () => $this->guard($request, $transfer, true));
        $plain = $read['plaintext'];
        $metadata = $read['source'];
        unset($read);
        try {
            $info = $this->files->information($metadata['original_name'], $plain);
            $bytes = $this->bytes($plain);
            $sourceHash = $this->sourceHash($transfer, $metadata, $info, $bytes);
            // Genuine durable reservation commits before the first ciphertext filesystem write.
            $transfer = DB::transaction(function () use ($request, $transfer, $info, $bytes, $sourceHash): BoardAssetTransfer {
                $ctx = $this->guard($request, $transfer, true);
                $row = BoardAssetTransfer::lockForUpdate()->findOrFail($transfer->id);
                abort_unless($row->state === 'pending' && $ctx['read']['item']->version === $row->item_version, 409);
                $receipt = $this->ledger->claim($request->user(), $ctx['plan']->data['boundary'], $ctx['plan']->data['batch_key'], self::identity($row),
                    ['request_key' => $row->request_key, 'revision' => 1, 'source_fingerprint' => $sourceHash, 'target_fingerprint' => null, 'previous_receipt_id' => null]);
                abort_unless($receipt['state'] === 'claimed', 409);
                $row->update(['state' => 'reserved', 'operation_id' => $receipt['id'], 'size_bytes' => $info['size_bytes'], 'content_hmac' => $bytes, 'source_hmac' => $sourceHash]);
                $this->guard($request, $row, true);

                return $row;
            });

            return DB::transaction(function () use ($request, $transfer, $plain, $metadata): array {
                $row = $this->writable($request, $transfer, $plain, $metadata);
                $this->files->uploadBoardReserved($request, $row, $plain, $metadata);
                $file = Attachment::findOrFail($row->file_id);
                $target = $this->target($request, $row, $file);
                $ctx = $this->guard($request, $row, true);
                $receipt = $this->ledger->finish($request->user(), $ctx['plan']->data['boundary'], $row->operation_id, $row->request_key,
                    ['state' => 'verified', 'target_type' => self::TARGET_TYPE, 'target_id' => $file->id, 'result_fingerprint' => $target]);
                abort_unless($receipt['state'] === 'verified', 409);
                $row->update(['state' => 'committed', 'attachment_id' => $file->id, 'target_hmac' => $target]);
                $this->verify($request, $row->fresh());
                AuditLog::record($request->user(), 'import.board-asset', $row->item_id);
                $this->verify($request, $row->fresh());

                return ['state' => 'verified', 'replayed' => false];
            });
        } finally {
            sodium_memzero($plain);
        }
    }

    public function writable(Request $request, BoardAssetTransfer $transfer, #[\SensitiveParameter] string $plain, #[\SensitiveParameter] array $source): BoardAssetTransfer
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $ctx = $this->guard($request, $transfer, true);
        $row = BoardAssetTransfer::lockForUpdate()->findOrFail($transfer->id);
        $op = Operation::lockForUpdate()->findOrFail($row->operation_id);
        $map = Mapping::lockForUpdate()->findOrFail($op->mapping_id);
        Item::lockForUpdate()->findOrFail($row->item_id);
        $info = $this->files->information($source['original_name'], $plain);
        $this->sourceMetadata($ctx, $source);
        abort_unless($row->state === 'reserved' && $row->actor_id === $request->user()->id && $op->state === 'claimed' && $op->actor_id === $row->actor_id
            && $op->request_key === $row->request_key && $op->batch_id === $ctx['plan']->data['batch_key'] && $op->reservation_expires_at->isFuture()
            && $map->boundary === $ctx['plan']->data['boundary'] && $map->provider === 'monday' && $map->source_account === $ctx['plan']->data['account_id']
            && $map->state === 'claimed' && $map->only(array_keys(self::identity($row))) === self::identity($row)
            && $ctx['read']['item']->version === $row->item_version && ! Attachment::where('private_path', $row->private_path)->exists() && ! $this->storage->exists($row)
            && $row->size_bytes === $info['size_bytes'] && hash_equals($row->content_hmac, $this->bytes($plain))
            && hash_equals($row->source_hmac, $op->source_fingerprint) && hash_equals($row->source_hmac, $this->sourceHash($row, $source, $info, $row->content_hmac)), 409);

        return $row;
    }

    public function afterPersist(Request $request, BoardAssetTransfer $transfer): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $ctx = $this->guard($request, $transfer, true);
        $row = BoardAssetTransfer::findOrFail($transfer->id);
        abort_unless($row->state === 'reserved' && $ctx['read']['item']->version === $row->item_version + 1
            && Attachment::whereKey($row->file_id)->where('item_id', $row->item_id)->where('created_by', $row->actor_id)->exists(), 409);
    }

    public function readable(Request $request, BoardAssetTransfer $transfer, Attachment $file): void
    {
        $ctx = $this->guard($request, $transfer);
        abort_unless(Access::has($request->user(), 'files.download') && $file->id === $ctx['row']->file_id && $file->item_id === $ctx['row']->item_id
            && $file->installation_id === Installation::manifest()['id'] && $file->deleted_at === null && $this->storage->current($ctx['row'], $file), 409);
        if ($ctx['row']->state === 'committed') {
            $this->committedMetadata($ctx['row'], $file, $ctx['read']['mapping']);
        } else {
            abort_unless(DB::transactionLevel() > 0 && $ctx['row']->state === 'reserved' && $ctx['row']->actor_id === $request->user()->id, 409);
        }
    }

    /** Metadata is emitted only after the same canonical parent/version authorization as bytes. */
    public function metadata(Request $request, int $mappingId): array
    {
        $result = [];
        foreach (BoardAssetTransfer::where('thread_mapping_id', $mappingId)->where('state', 'committed')->orderBy('created_at')->get() as $row) {
            $this->guard($request, $row);
            $file = Attachment::findOrFail($row->attachment_id);
            $this->readable($request, $row, $file);
            $result[] = ['transfer_id' => $row->id, 'reply_id' => $row->reply_id, 'source_index' => $row->source_index];
        }
        $this->context->actor($request);

        return $result;
    }

    public function download(Request $request, int $mappingId, string $transferId): StreamedResponse
    {
        $row = BoardAssetTransfer::where('thread_mapping_id', $mappingId)->findOrFail(Metadata::uuid($transferId));
        $this->verify($request, $row);

        return response()->streamDownload(function () use ($request, $row): void {
            $this->verify($request, $row->fresh());
            $file = Attachment::findOrFail($row->attachment_id);
            $read = $this->files->inspectStored($request, $file, $row);
            $plain = $read['plaintext'];
            unset($read);
            try {
                abort_unless(hash_equals($row->content_hmac, $this->bytes($plain)), 409);
                $this->readable($request, $row->fresh(), $file->fresh());
                $this->context->actor($request);
                echo $plain;
            } finally {
                sodium_memzero($plain);
            }
        }, 'protected-board-image', ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Explicit cleanup quarantines an uncommitted reservation; it never adopts or repeats it. */
    public function reconcile(Request $request, string $id): array
    {
        abort_unless(DB::transactionLevel() === 0 && array_diff(array_keys($request->all()), ['cleanup']) === [], 409);
        $input = $request->validate(['cleanup' => 'sometimes|boolean']);

        return DB::transaction(function () use ($request, $id, $input): array {
            $row = BoardAssetTransfer::lockForUpdate()->findOrFail(Metadata::uuid($id));
            $ctx = $this->guard($request, $row);
            if ($row->state === 'committed') {
                $this->verify($request, $row);

                return ['state' => 'committed', 'can_cleanup' => false];
            }
            abort_unless(! Attachment::where('private_path', $row->private_path)->exists() && ! Attachment::whereKey($row->file_id)->exists(), 409);
            if (! ($input['cleanup'] ?? false) || $row->state === 'cleaned') {
                return ['state' => $row->state, 'ciphertext_exists' => $this->storage->exists($row),
                    'can_cleanup' => $row->state === 'reserved' && $row->actor_id === $request->user()->id];
            }
            abort_unless($row->state === 'reserved' && $row->actor_id === $request->user()->id, 403);
            $op = Operation::findOrFail($row->operation_id);
            Mapping::lockForUpdate()->findOrFail($op->mapping_id);
            $op = Operation::lockForUpdate()->findOrFail($op->id);
            abort_unless($op->state !== 'verified', 409);
            if ($op->state === 'claimed') {
                $this->ledger->finish($request->user(), $ctx['plan']->data['boundary'], $op->id, $row->request_key, ['state' => 'failed', 'error_code' => 'operation_failed']);
            }
            $this->guard($request, $row);
            $this->storage->cleanup($row);
            $row->update(['state' => 'cleaned', 'reconciled_by' => $request->user()->id, 'reconciled_at' => now()]);
            $this->guard($request, $row);

            return ['state' => 'cleaned', 'can_cleanup' => false, 'ledger_quarantine_retained' => true];
        });
    }

    private function guard(Request $request, BoardAssetTransfer $transfer, bool $write = false): array
    {
        $plan = Plan::load();
        $row = BoardAssetTransfer::findOrFail($transfer->id);
        abort_unless($row->installation_id === Installation::manifest()['id'] && hash_equals($row->plan_hash, $plan->hash) && $row->board_id === $plan->data['board_id'], 409);
        $thread = $plan->thread($row->post_id);
        $matches = array_values(array_filter($thread['assets'], fn ($a) => $a['request_key'] === $row->request_key));
        abort_unless(count($matches) === 1 && $matches[0]['asset_id'] === $row->asset_id && $matches[0]['reply_id'] === $row->reply_id
            && $matches[0]['source_index'] === $row->source_index && Plan::occurrence($row->board_id, $row->post_id, $matches[0]) === $row->occurrence_key
            && $row->private_path === $this->storage->path($row->id) && hash_equals($row->storage_boundary, $this->storage->boundary()), 409);
        $source = $plan->source($thread);
        $this->context->require($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $source, $write);
        abort_unless(Access::has($request->user(), $write ? 'files.upload' : 'files.download'), 403);
        if ($write || in_array($row->state, ['pending', 'reserved'], true)) {
            abort_unless($row->actor_id === $request->user()->id, 409);
        }
        $read = $this->notes->forTransfer($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $source, $row);
        abort_unless($read['item']->id === $row->item_id && $read['mapping']->id === $row->thread_mapping_id
            && BoardDiscussionOriginals::hasAsset($read['original'], $row->post_id, $row->reply_id, $row->asset_id), 409);
        $entry = $read['original']['post'];
        if ($row->reply_id !== null) {
            $replies = array_values(array_filter($entry['replies'], fn ($r) => $r['id'] === $row->reply_id && $r['parent_id'] === $row->post_id));
            abort_unless(count($replies) === 1, 409);
            $entry = $replies[0];
        }
        abort_unless(($entry['assets'][$row->source_index]['id'] ?? null) === $row->asset_id, 409);

        $this->context->actor($request, $write);
        abort_unless(Access::has($request->user(), $write ? 'files.upload' : 'files.download'), 403);

        return compact('plan', 'row', 'thread', 'source', 'read');
    }

    private function sourceMetadata(array $ctx, #[\SensitiveParameter] array $source): void
    {
        Metadata::exact($source, ['provider', 'board_id', 'post_id', 'reply_id', 'asset_id', 'source_index', 'original_name', 'file_extension', 'created_at', 'creator_id', 'creator']);
        $row = $ctx['row'];
        abort_unless($source['provider'] === 'monday' && $source['board_id'] === $row->board_id && $source['post_id'] === $row->post_id && $source['reply_id'] === $row->reply_id
            && $source['asset_id'] === $row->asset_id && $source['source_index'] === $row->source_index && is_string($source['original_name'])
            && is_string($source['file_extension']) && preg_match('/^\.?[A-Za-z0-9]{1,16}$/D', $source['file_extension']) === 1
            && ($source['created_at'] === null || is_string($source['created_at']) && strlen($source['created_at']) <= 128)
            && $source['creator_id'] === null && $source['creator'] === null, 422);
    }

    private function verify(Request $request, BoardAssetTransfer $transfer): void
    {
        $ctx = $this->guard($request, $transfer);
        $file = Attachment::findOrFail($ctx['row']->attachment_id);
        $this->committedMetadata($ctx['row'], $file, $ctx['read']['mapping']);
        abort_unless(hash_equals($ctx['row']->target_hmac, $this->target($request, $ctx['row'], $file)), 409);
        $this->guard($request, $transfer);
    }

    private function target(Request $request, BoardAssetTransfer $transfer, Attachment $file): string
    {
        $read = $this->files->inspectStored($request, $file, $transfer);
        $plain = $read['plaintext'];
        unset($read['plaintext']);
        try {
            $ctx = $this->guard($request, $transfer);
            $this->sourceMetadata($ctx, $read['metadata']['source']);
            $info = $this->files->information($read['metadata']['source']['original_name'], $plain);
            abort_unless($info['size_bytes'] === $transfer->size_bytes && hash_equals($transfer->content_hmac, $this->bytes($plain))
                && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true), 409);

            return $this->digest('target', [$file->only(['id', 'item_id', 'installation_id', 'size_bytes', 'created_by', 'created_at']), $read['metadata'], $transfer->content_hmac]);
        } finally {
            sodium_memzero($plain);
        }
    }

    private function sourceHash(BoardAssetTransfer $transfer, #[\SensitiveParameter] array $source, array $info, string $bytes): string
    {
        return $this->digest('source', [$transfer->plan_hash, $transfer->thread_mapping_id, self::identity($transfer), $source, $info, $bytes]);
    }

    private function bytes(#[\SensitiveParameter] string $plain): string
    {
        return hash_hmac('sha256', "vault-board-file:bytes\0".$plain, app('encrypter')->getKey());
    }

    private function digest(string $purpose, #[\SensitiveParameter] array $value): string
    {
        return hash_hmac('sha256', "vault-board-file:v1:$purpose\0".SourceActivityEnvelope::json($value), app('encrypter')->getKey());
    }

    public static function identity(BoardAssetTransfer $transfer): array
    {
        return ['board_id' => $transfer->board_id, 'entity_type' => 'asset', 'entity_id' => $transfer->asset_id,
            'target_role' => self::ROLE, 'relation_key' => $transfer->occurrence_key];
    }

    /** Exact journal set explains every native file/version increment, independently of original-content HMAC. */
    public function assertParentVersion(Request $request, Item $item, Mapping $thread, ?BoardAssetTransfer $inFlight = null): void
    {
        app(Context::class)->actor($request);
        $transfers = BoardAssetTransfer::where('item_id', $item->id)->where('state', 'committed')->orderBy('item_version')->get();
        $files = Attachment::where('item_id', $item->id)->get(['id', 'item_id', 'installation_id', 'size_bytes', 'created_by', 'deleted_at'])->keyBy('id');
        $expected = [];
        $version = 1;
        $lastActor = $item->created_by;
        foreach ($transfers as $transfer) {
            abort_unless($transfer->installation_id === Installation::manifest()['id'] && $transfer->thread_mapping_id === $thread->id
                && $transfer->item_version === $version && $transfer->file_id === $transfer->attachment_id && isset($files[$transfer->file_id]), 409);
            $this->committedMetadata($transfer, $files[$transfer->file_id], $thread);
            $expected[] = $transfer->file_id;
            $lastActor = $transfer->actor_id;
            $version++;
        }
        if ($inFlight !== null) {
            $active = BoardAssetTransfer::findOrFail($inFlight->id);
            $op = Operation::findOrFail($active->operation_id);
            $map = Mapping::findOrFail($op->mapping_id);
            abort_unless($active->state === 'reserved' && $active->installation_id === Installation::manifest()['id'] && $active->thread_mapping_id === $thread->id
                && $active->item_id === $item->id && $active->item_version === $version && $active->actor_id === $request->user()->id
                && $op->state === 'claimed' && $op->actor_id === $active->actor_id && $op->request_key === $active->request_key
                && $op->reservation_expires_at->isFuture() && $map->state === 'claimed'
                && $map->boundary === $thread->boundary && $map->provider === $thread->provider && $map->source_account === $thread->source_account
                && $map->only(array_keys(self::identity($active))) === self::identity($active)
                && hash_equals($active->source_hmac, $op->source_fingerprint), 409);
            if (isset($files[$active->file_id])) {
                $file = $files[$active->file_id];
                abort_unless($file->installation_id === $active->installation_id && $file->created_by === $active->actor_id
                    && $file->size_bytes === $active->size_bytes && $file->deleted_at === null && $active->attachment_id === null, 409);
                $expected[] = $active->file_id;
                $lastActor = $active->actor_id;
                $version++;
            }
        }
        $actual = array_map('strval', $files->keys()->all());
        sort($actual);
        sort($expected);
        abort_unless($actual === $expected && $item->version === $version && $item->updated_by === $lastActor, 409);
        app(Context::class)->actor($request);
    }

    private function committedMetadata(BoardAssetTransfer $transfer, Attachment $file, Mapping $thread): void
    {
        $op = Operation::findOrFail($transfer->operation_id);
        $map = Mapping::findOrFail($op->mapping_id);
        abort_unless($file->installation_id === $transfer->installation_id && $file->item_id === $transfer->item_id && $file->created_by === $transfer->actor_id
            && $file->deleted_at === null && $file->size_bytes === $transfer->size_bytes && $op->state === 'verified' && $op->actor_id === $transfer->actor_id
            && $op->request_key === $transfer->request_key && $op->result_target_type === self::TARGET_TYPE && $op->result_target_id === $file->id
            && $map->state === 'verified' && $map->target_type === self::TARGET_TYPE && $map->target_id === $file->id
            && $map->boundary === $thread->boundary && $map->provider === $thread->provider && $map->source_account === $thread->source_account
            && $map->only(array_keys(self::identity($transfer))) === self::identity($transfer)
            && hash_equals($transfer->source_hmac, $op->source_fingerprint) && hash_equals($transfer->target_hmac, $op->result_fingerprint), 409);
    }
}
