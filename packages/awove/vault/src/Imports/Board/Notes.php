<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Installation;
use Awove\Vault\Models\Attachment;
use Awove\Vault\Models\BoardAssetTransfer;
use Awove\Vault\Models\Item;
use Awove\Vault\Records;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Genuine immutable encrypted Board threads, without Item updates or ActivityLog identities. */
final class Notes
{
    public const TARGET_TYPE = 'vault.source-board-thread';

    public const ROLE = 'source-board-thread';

    public const TITLE = 'Protected board discussion';

    public function __construct(private Context $context, private Ledger $ledger, private Records $records) {}

    public static function source(DocumentSource $source): array
    {
        return ['board_id' => $source->data['source_parent_id'], 'entity_type' => 'board-post', 'entity_id' => $source->data['post_id'],
            'target_role' => self::ROLE, 'relation_key' => 'primary'];
    }

    public function preserve(Request $request, string $boundary, string $batchId, int $identityId, string $requestKey, #[SensitiveParameter] array $source, #[SensitiveParameter] array $payload): array
    {
        return $this->guarded(function () use ($request, $boundary, $batchId, $identityId, $requestKey, $source, $payload): array {
            $this->context->actor($request, true);
            abort_unless(DB::transactionLevel() === 0, 409);
            $source = DocumentSource::from($source);
            $original = BoardDiscussionOriginals::validate($source, $payload);
            foreach (BoardDiscussionOriginals::attribution($original['post']) as $key => $value) {
                abort_unless($source->data[$key] === $value, 422);
            }
            $requestKey = Metadata::uuid($requestKey);

            return DB::transaction(function () use ($request, $boundary, $batchId, $identityId, $requestKey, $source, $original): array {
                $ctx = $this->context->require($request, $boundary, $batchId, $identityId, $source, true);
                $mapping = $this->canonical($ctx['batch'], $source, true);
                $ctx['policy']->authorizeOriginal($ctx['user'], $ctx['batch'], $ctx['identity'], $ctx['board'], $source, $original);
                $stored = ['schema' => 1, 'source' => $source->data, 'identity_mapping_id' => $identityId,
                    'context_fingerprint' => $this->digest('context', [$ctx['facts']]), 'originals' => $original];
                $native = NoteCodec::encode($stored);
                $sourceHash = $this->digest('source', [$this->identity($ctx['batch'], $source), $stored]);
                $existing = $mapping?->target_id === null ? null : $this->read($request, $boundary, $batchId, $identityId, $source);
                $previous = Operation::where('batch_id', $batchId)->where('request_key', $requestKey)->first();
                $receipt = $this->ledger->claim($ctx['user'], $boundary, $batchId, self::source($source),
                    ['request_key' => $requestKey, 'revision' => 1, 'source_fingerprint' => $sourceHash,
                        'target_fingerprint' => $previous ? $previous->observed_target_fingerprint : ($existing['fingerprint'] ?? null), 'previous_receipt_id' => null]);
                if ($receipt['state'] !== 'claimed') {
                    $this->context->require($request, $boundary, $batchId, $identityId, $source, true);

                    return ['state' => $receipt['state'], 'item_id' => $receipt['state'] === 'verified' ? $existing['item']->id : null, 'receipt' => $receipt];
                }
                $write = clone $request;
                $write->headers->set('Content-Type', 'application/json');
                $write->setJson(new InputBag(['customer_type' => 'companies', 'customer_id' => (int) $ctx['identity']->target_id,
                    'title' => self::TITLE, 'type' => 'note', 'level' => 1, 'payload' => $native]));
                $item = $this->records->create($write);
                $this->context->actor($request, true);
                abort_unless($this->records->decrypt($item->fresh()) === $native, 503);
                $fingerprint = $this->fingerprint($item->fresh(), $stored);
                $fresh = $this->context->require($request, $boundary, $batchId, $identityId, $source, true);
                abort_unless(hash_equals($stored['context_fingerprint'], $this->digest('context', [$fresh['facts']])), 409);
                $finished = $this->ledger->finish($ctx['user'], $boundary, $receipt['id'], $requestKey,
                    ['state' => 'verified', 'target_type' => self::TARGET_TYPE, 'target_id' => $item->id, 'result_fingerprint' => $fingerprint]);
                abort_unless($finished['state'] === 'verified', 409);
                $read = $this->read($request, $boundary, $batchId, $identityId, $source);
                abort_unless(SourceActivityEnvelope::json($read['original']) === SourceActivityEnvelope::json($original), 503);
                $this->context->require($request, $boundary, $batchId, $identityId, $source, true);

                return ['state' => 'verified', 'item_id' => $item->id, 'receipt' => $finished];
            });
        });
    }

    /** Dedicated trusted context checked before plaintext; callers cannot authorize a free target ID. */
    public function entry(Request $request, string $boundary, string $batchId, int $identityId, #[SensitiveParameter] array $source): array
    {
        return $this->guarded(function () use ($request, $boundary, $batchId, $identityId, $source): array {
            $r = $this->read($request, $boundary, $batchId, $identityId, DocumentSource::from($source));

            return ['schema' => 1, 'kind' => 'board-thread', 'custodian' => 'vault', 'source' => $source, 'originals' => $r['original']];
        });
    }

    /** @internal Only the exact durable journal may explain an in-flight native attachment increment. */
    public function forTransfer(Request $request, string $boundary, string $batchId, int $identityId, DocumentSource $source, BoardAssetTransfer $transfer): array
    {
        return $this->read($request, $boundary, $batchId, $identityId, $source, $transfer->state === 'reserved' && Attachment::whereKey($transfer->file_id)->exists() ? $transfer : null);
    }

    /** No encrypted fields or filenames are loaded by discovery. */
    public function metadata(Request $request, string $boundary, string $batchId, int $identityId, DocumentSource $source): array
    {
        $ctx = $this->context->require($request, $boundary, $batchId, $identityId, $source);
        $mapping = $this->canonical($ctx['batch'], $source);
        abort_unless($mapping && $mapping->state === 'verified' && is_string($mapping->target_id), 404);
        $operation = Operation::where('mapping_id', $mapping->id)->where('state', 'verified')->where('result_target_type', self::TARGET_TYPE)
            ->where('result_target_id', $mapping->target_id)->orderBy('id')->firstOrFail();
        $item = Item::where('installation_id', Installation::manifest()['id'])->findOrFail($mapping->target_id);
        abort_unless($item->type === 'note' && $item->title === self::TITLE && $item->level === 1 && $item->contact_id === null
            && $item->company_id === (int) $ctx['identity']->target_id && $item->created_by === $operation->actor_id, 409);
        app(Assets::class)->assertParentVersion($request, $item, $mapping);
        $fresh = $this->context->require($request, $boundary, $batchId, $identityId, $source);
        $current = $this->canonical($fresh['batch'], $source);
        abort_unless($current && $current->state === 'verified' && $current->id === $mapping->id && $current->target_id === $item->id
            && $ctx['facts'] === $fresh['facts'], 409);
        $accepted = $operation->fresh();
        abort_unless($accepted && $accepted->state === 'verified' && $accepted->mapping_id === $mapping->id
            && $accepted->result_target_type === self::TARGET_TYPE && $accepted->result_target_id === $item->id
            && $accepted->source_fingerprint === $operation->source_fingerprint && $accepted->result_fingerprint === $operation->result_fingerprint, 409);
        $this->context->actor($request);

        return ['mapping_id' => (int) $mapping->id, 'board_id' => $source->data['source_parent_id'], 'post_id' => $source->data['post_id']];
    }

    public function export(Request $request, string $boundary, string $batchId, int $identityId, array $source): StreamedResponse
    {
        $this->entry($request, $boundary, $batchId, $identityId, $source);

        return response()->streamDownload(function () use ($request, $boundary, $batchId, $identityId, $source): void {
            $bytes = BoardDiscussionOriginals::HEADER.SourceActivityEnvelope::json($this->entry($request, $boundary, $batchId, $identityId, $source));
            try {
                $this->context->require($request, $boundary, $batchId, $identityId, DocumentSource::from($source));
                echo $bytes;
            } finally {
                sodium_memzero($bytes);
            }
        }, 'protected-board-discussion.txt', ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function read(Request $request, string $boundary, string $batchId, int $identityId, DocumentSource $source, ?BoardAssetTransfer $transfer = null): array
    {
        $ctx = $this->context->require($request, $boundary, $batchId, $identityId, $source);
        $mapping = $this->canonical($ctx['batch'], $source);
        abort_unless($mapping && $mapping->state === 'verified' && is_string($mapping->target_id), 409);
        $operation = Operation::where('mapping_id', $mapping->id)->where('state', 'verified')->where('result_target_type', self::TARGET_TYPE)
            ->where('result_target_id', $mapping->target_id)->orderBy('id')->firstOrFail();
        $origin = Batch::findOrFail($operation->batch_id);
        abort_unless($origin->boundary === $boundary && $origin->provider === $ctx['batch']->provider && $origin->source_account === $ctx['batch']->source_account, 409);
        $item = Item::where('installation_id', Installation::manifest()['id'])->findOrFail($mapping->target_id);
        abort_unless($item->type === 'note' && $item->title === self::TITLE && $item->level === 1 && $item->contact_id === null
            && $item->company_id === (int) $ctx['identity']->target_id && $item->created_by === $operation->actor_id, 409);
        app(Assets::class)->assertParentVersion($request, $item, $mapping, $transfer);
        $this->context->actor($request);
        $stored = NoteCodec::decode($this->records->decrypt($item));
        Metadata::exact($stored, ['schema', 'source', 'identity_mapping_id', 'context_fingerprint', 'originals']);
        abort_unless($stored['schema'] === 1 && $stored['identity_mapping_id'] === $identityId
            && SourceActivityEnvelope::json($stored['source']) === SourceActivityEnvelope::json($source->data)
            && hash_equals($stored['context_fingerprint'], $this->digest('context', [$ctx['facts']])), 409);
        $original = BoardDiscussionOriginals::validate($source, $stored['originals']);
        $fingerprint = $this->fingerprint($item, $stored);
        abort_unless(hash_equals($operation->source_fingerprint, $this->digest('source', [$this->identity($origin, $source), $stored]))
            && hash_equals($operation->result_fingerprint, $fingerprint), 409);
        $ctx['policy']->authorizeOriginal($ctx['user'], $ctx['batch'], $ctx['identity'], $ctx['board'], $source, $original);
        $fresh = $this->context->require($request, $boundary, $batchId, $identityId, $source);
        abort_unless(hash_equals($stored['context_fingerprint'], $this->digest('context', [$fresh['facts']])), 409);
        $current = $item->fresh();
        app(Assets::class)->assertParentVersion($request, $current, $mapping, $transfer);
        abort_unless(hash_equals($fingerprint, $this->fingerprint($current, NoteCodec::decode($this->records->decrypt($current)))), 409);
        $canonical = $this->canonical($ctx['batch'], $source);
        abort_unless($canonical && $canonical->id === $mapping->id && $canonical->state === 'verified' && $canonical->target_id === $item->id, 409);
        $accepted = $operation->fresh();
        abort_unless($accepted && $accepted->state === 'verified' && $accepted->mapping_id === $mapping->id && $accepted->result_target_type === self::TARGET_TYPE
            && $accepted->result_target_id === $item->id && hash_equals($accepted->source_fingerprint, $operation->source_fingerprint)
            && hash_equals($accepted->result_fingerprint, $fingerprint) && $mapping->fresh()->state === 'verified', 409);
        $this->context->actor($request);

        return compact('item', 'original', 'fingerprint', 'mapping', 'operation');
    }

    private function canonical(Batch $batch, DocumentSource $source, bool $lock = false): ?Mapping
    {
        $m = Mapping::where('boundary', $batch->boundary)->where('provider', $batch->provider)->where('source_account', $batch->source_account)
            ->where(self::source($source))->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($m === null || $m->target_type === null || $m->target_type === self::TARGET_TYPE, 409);

        return $m;
    }

    private function identity(Batch $batch, DocumentSource $source): array
    {
        return [$batch->boundary, $batch->provider, $batch->source_account, self::source($source), 1];
    }

    private function fingerprint(Item $item, #[SensitiveParameter] array $stored): string
    {
        // Version/latest actor are independently accounted by exact committed attachment journals.
        // Existing SourceEvents fingerprints are deliberately unchanged.
        return $this->digest('target', [$item->only(['id', 'installation_id', 'contact_id', 'company_id', 'title', 'type', 'level', 'created_by', 'created_at']), $stored]);
    }

    private function digest(string $purpose, #[SensitiveParameter] array $values): string
    {
        return hash_hmac('sha256', "vault-board-thread:v1:$purpose\0".SourceActivityEnvelope::json($values), app('encrypter')->getKey());
    }

    private function guarded(\Closure $work): array
    {
        try {
            return $work();
        } catch (AuthorizationException|HttpExceptionInterface|ValidationException $error) {
            throw $error;
        } catch (\Throwable) {
            abort(503, 'Protected board discussion is unavailable.');
        }
    }
}
