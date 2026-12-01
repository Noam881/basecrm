<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivityReviewContext;
use Awove\Core\Installation;
use Awove\Vault\Access;
use Awove\Vault\Models\Attachment;
use Awove\Vault\Models\Item;
use Awove\Vault\Records;
use Awove\Vault\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Immutable protected originals: no source transport, background jobs, ordinary CRUD or plaintext staging. */
final class SourceEvents
{
    public const TARGET_TYPE = 'vault.source-activity';

    public function __construct(private SourceActivityLedger $canonical, private Ledger $ledger, private SourceEventSources $sources, private Records $records) {}

    public function preserve(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, string $requestKey, #[SensitiveParameter] array $context, #[SensitiveParameter] array $payload): array
    {
        return $this->guarded(function () use ($request, $boundary, $batchId, $identityId, $boardId, $requestKey, $context, $payload): array {
            $this->actor($request, true);
            abort_unless(DB::transactionLevel() === 0, 409);
            $context = SourceActivityReviewContext::validate($context);
            $originals = SourceActivityOriginals::from($payload);
            abort_unless($originals->metadata() === $context['metadata'], 422);
            $requestKey = Metadata::uuid($requestKey);

            return DB::transaction(function () use ($request, $boundary, $batchId, $identityId, $boardId, $requestKey, $context, $originals): array {
                [$user, $batch, $review] = $this->review($request, $boundary, $batchId, $identityId, $boardId, $context, true);
                $identity = SourceActivityReviewContext::identity($batch, $review['board'], $context);
                $mapping = $this->canonical->assertCustody($batch, $identity, self::TARGET_TYPE, true);
                $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context)->authorizeOriginal($user, $batch, $review['identity'], $review['board'], $context, $originals);
                $facts = $this->digest('context', [$review['facts']]);
                $stored = ['schema' => 1, 'context' => $context, 'identity_mapping_id' => $identityId, 'board_mapping_id' => $boardId,
                    'context_fingerprint' => $facts, 'originals' => SourceActivityEnvelope::encode($originals)];
                // Existing native note limits remain authoritative; oversize stays pending, never truncated.
                $native = $this->native($stored);
                $sourceHash = $this->digest('source', [$identity->versioned(), $stored]);
                $existing = $mapping?->target_id === null ? null : $this->read($request, $boundary, $batchId, $identityId, $boardId, $context);
                $previous = Operation::where('batch_id', $batch->id)->where('request_key', $requestKey)->first();
                $receipt = $this->canonical->claim($user, $boundary, $batchId, $identity, self::TARGET_TYPE,
                    ['request_key' => $requestKey, 'revision' => 1, 'source_fingerprint' => $sourceHash,
                        'target_fingerprint' => $previous ? $previous->observed_target_fingerprint : ($existing['fingerprint'] ?? null), 'previous_receipt_id' => null]);
                if ($receipt['state'] !== 'claimed') {
                    $this->review($request, $boundary, $batchId, $identityId, $boardId, $context, true);

                    return ['state' => $receipt['state'], 'item_id' => $receipt['state'] === 'verified' ? $existing['item']->id : null, 'receipt' => $receipt];
                }
                $write = clone $request;
                $write->headers->set('Content-Type', 'application/json');
                $write->setJson(new InputBag(['customer_type' => 'companies', 'customer_id' => (int) $review['identity']->target_id,
                    'title' => 'Protected source activity', 'type' => 'note', 'level' => 1, 'payload' => $native]));
                $item = $this->records->create($write);
                $this->actor($request, true);
                abort_unless($this->records->decrypt($item->fresh()) === $native, 503);
                $fingerprint = $this->fingerprint($item->fresh(), $stored);
                $fresh = $this->review($request, $boundary, $batchId, $identityId, $boardId, $context, true)[2];
                abort_unless(hash_equals($facts, $this->digest('context', [$fresh['facts']])), 409);
                $finished = $this->ledger->finish($user, $boundary, $receipt['id'], $requestKey,
                    ['state' => 'verified', 'target_type' => self::TARGET_TYPE, 'target_id' => $item->id, 'result_fingerprint' => $fingerprint]);
                abort_unless($finished['state'] === 'verified', 409);
                $read = $this->read($request, $boundary, $batchId, $identityId, $boardId, $context);
                abort_unless(SourceActivityEnvelope::json($read['originals']->original()) === SourceActivityEnvelope::json($originals->original()), 503);
                $this->review($request, $boundary, $batchId, $identityId, $boardId, $context, true);

                return ['state' => 'verified', 'item_id' => $item->id, 'receipt' => $finished];
            });
        });
    }

    /** Trusted source context is mandatory and checked BEFORE decrypting; no free target selector. */
    public function entry(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): array
    {
        return $this->guarded(function () use ($request, $boundary, $batchId, $identityId, $boardId, $context): array {
            $read = $this->read($request, $boundary, $batchId, $identityId, $boardId, SourceActivityReviewContext::validate($context));

            return ['schema' => 1, 'custodian' => 'vault', 'context' => $context, 'originals' => $read['originals']->original()];
        });
    }

    public function export(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): StreamedResponse
    {
        // Do not retain decrypted values inside a delayed callback. Its complete reader runs again at output time.
        $this->entry($request, $boundary, $batchId, $identityId, $boardId, $context);

        return response()->streamDownload(function () use ($request, $boundary, $batchId, $identityId, $boardId, $context): void {
            $bytes = SourceActivityEnvelope::json($this->entry($request, $boundary, $batchId, $identityId, $boardId, $context));
            try {
                $this->review($request, $boundary, $batchId, $identityId, $boardId, $context);
                echo $bytes;
            } finally {
                sodium_memzero($bytes);
            }
        }, 'protected-source-activity.json', ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function read(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): array
    {
        [$user, $batch, $review, $identity, $mapping, $operation, $item] = $this->locate($request, $boundary, $batchId, $identityId, $boardId, $context);
        // Current module/parent/reference Gates and whole-original policy have all passed before raw loading.
        $this->actor($request);
        $native = $this->records->decrypt($item);
        $stored = $this->unpack($native);
        $keys = ['schema', 'context', 'identity_mapping_id', 'board_mapping_id', 'context_fingerprint', 'originals'];
        abort_unless(array_diff(array_keys($stored), $keys) === [] && array_diff($keys, array_keys($stored)) === [] && $stored['schema'] === 1
            && $stored['identity_mapping_id'] === $identityId && $stored['board_mapping_id'] === $boardId
            && SourceActivityEnvelope::json($stored['context']) === SourceActivityEnvelope::json($context)
            && hash_equals($stored['context_fingerprint'], $this->digest('context', [$review['facts']])), 409);
        $originals = SourceActivityEnvelope::decode($stored['originals']);
        $originals->assertIdentity($identity);
        $fingerprint = $this->fingerprint($item, $stored);
        abort_unless($originals->metadata() === $context['metadata'] && hash_equals($operation->source_fingerprint, $this->digest('source', [$identity->versioned(), $stored]))
            && hash_equals($operation->result_fingerprint, $fingerprint), 409);
        $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context)->authorizeOriginal($user, $batch, $review['identity'], $review['board'], $context, $originals);
        $fresh = $this->review($request, $boundary, $batchId, $identityId, $boardId, $context)[2];
        abort_unless(hash_equals($stored['context_fingerprint'], $this->digest('context', [$fresh['facts']]))
            && hash_equals($fingerprint, $this->fingerprint($item->fresh(), $this->unpack($this->records->decrypt($item->fresh())))), 409);
        $canonical = $this->canonical->assertCustody($batch, $identity, self::TARGET_TYPE);
        $accepted = $operation->fresh();
        abort_unless($canonical && $canonical->id === $mapping->id && $canonical->state === 'verified'
            && $canonical->target_id === $item->id && $accepted && $accepted->state === 'verified'
            && $accepted->mapping_id === $canonical->id && $accepted->batch_id === $operation->batch_id
            && $accepted->result_target_type === self::TARGET_TYPE && $accepted->result_target_id === $item->id
            && hash_equals($accepted->source_fingerprint, $operation->source_fingerprint)
            && hash_equals($accepted->result_fingerprint, $fingerprint), 409);
        $this->actor($request);

        return compact('item', 'originals', 'fingerprint');
    }

    /** Authorized metadata only; this deliberately never decrypts the retained note. */
    public function metadata(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): array
    {
        return $this->guarded(function () use ($request, $boundary, $batchId, $identityId, $boardId, $context): array {
            $context = SourceActivityReviewContext::validate($context);
            [, , , , $mapping, , $item] = $this->locate($request, $boundary, $batchId, $identityId, $boardId, $context);
            $this->actor($request);

            return ['id' => (int) $mapping->id, 'event_id' => $context['metadata']['id'], 'event' => $context['metadata']['event'],
                'original_actor_id' => $context['metadata']['user_id'], 'original_time' => $context['metadata']['created_at'],
                'retained_at' => $item->created_at->toISOString()];
        });
    }

    private function locate(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): array
    {
        [$user, $batch, $review] = $this->review($request, $boundary, $batchId, $identityId, $boardId, $context);
        $identity = SourceActivityReviewContext::identity($batch, $review['board'], $context);
        $mapping = $this->canonical->assertCustody($batch, $identity, self::TARGET_TYPE);
        abort_unless($mapping && $mapping->state === 'verified' && is_string($mapping->target_id), 409);
        $operation = Operation::where('mapping_id', $mapping->id)->where('state', 'verified')->where('result_target_type', self::TARGET_TYPE)
            ->where('result_target_id', $mapping->target_id)->orderBy('id')->firstOrFail();
        $origin = Batch::findOrFail($operation->batch_id);
        abort_unless($origin->boundary === $batch->boundary && $origin->provider === $batch->provider && $origin->source_account === $batch->source_account, 409);
        $item = Item::where('installation_id', Installation::manifest()['id'])->findOrFail($mapping->target_id);
        abort_unless($item->type === 'note' && $item->title === 'Protected source activity' && $item->level === 1 && $item->version === 1
            && $item->contact_id === null && $item->company_id === (int) $review['identity']->target_id && $item->created_by === $operation->actor_id
            && $item->updated_by === $operation->actor_id && ! Attachment::where('item_id', $item->id)->exists(), 409);
        // The policy ran after the initial reference Gates. Recheck them before metadata can escape too.
        $freshUser = $this->actor($request);
        $fresh = SourceActivityReviewContext::verify($freshUser, $batch, $identityId, $boardId, $context);
        abort_unless(hash_equals($this->digest('context', [$review['facts']]), $this->digest('context', [$fresh['facts']])), 409);
        Access::authorize($freshUser, 'read', parent: Access::parent('companies', (int) $fresh['identity']->target_id));
        $this->actor($request);

        return [$user, $batch, $review, $identity, $mapping, $operation, $item];
    }

    private function review(Request $request, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context, bool $write = false): array
    {
        $user = $this->actor($request, $write);
        $batch = Batch::whereKey(Metadata::uuid($batchId))->when($write, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($batch->boundary === Metadata::digest($boundary) && hash_equals(Runtime::current()['boundary'], $boundary)
            && (! $write || $batch->state === 'open'), 409);
        $review = SourceActivityReviewContext::verify($user, $batch, $identityId, $boardId, $context, $write);
        Access::authorize($user, $write ? 'create' : 'read', parent: Access::parent('companies', (int) $review['identity']->target_id));
        $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context);
        $this->actor($request, $write);

        return [$user, $batch, $review];
    }

    private function actor(Request $request, bool $write = false)
    {
        ImportWindow::require($request);
        $user = Access::actor($request->user());
        abort_unless($user->can('imports.manage') && $user->can('vault.admin') && $user->can('vault.read') && (! $write || $user->can('vault.create')), 403);

        return $user;
    }

    private function native(#[SensitiveParameter] array $stored): array
    {
        $encoded = base64_encode(SourceActivityEnvelope::json($stored));
        $fields = [];
        foreach (str_split($encoded, 90000) as $index => $chunk) {
            $fields[] = ['id' => 'activity.part'.$index, 'label' => 'Protected source activity', 'type' => 'secret_multiline', 'value' => $chunk, 'order' => $index, 'hidden' => true];
        }

        return Schema::payload(['fields' => $fields, 'notes' => '']);
    }

    private function unpack(#[SensitiveParameter] array $native): array
    {
        $encoded = '';
        foreach ($native['fields'] ?? [] as $field) {
            abort_unless(is_string($field['value'] ?? null), 409);
            $encoded .= $field['value'];
        }
        $bytes = base64_decode($encoded, true);
        abort_unless(is_string($bytes) && base64_encode($bytes) === $encoded, 409);
        $stored = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        abort_unless(is_array($stored) && $this->native($stored) === $native, 409);

        return $stored;
    }

    private function fingerprint(Item $item, #[SensitiveParameter] array $stored): string
    {
        return $this->digest('target', [$item->only(['id', 'installation_id', 'contact_id', 'company_id', 'title', 'type', 'level', 'version', 'created_by', 'updated_by', 'created_at']), $stored]);
    }

    private function digest(string $purpose, #[SensitiveParameter] array $values): string
    {
        return hash_hmac('sha256', "vault-source-activity:v1:$purpose\0".SourceActivityEnvelope::json($values), app('encrypter')->getKey());
    }

    private function guarded(\Closure $work): array
    {
        try {
            return $work();
        } catch (AuthorizationException|HttpExceptionInterface|ValidationException $error) {
            throw $error;
        } catch (\Throwable) {
            abort(503, 'Protected source activity is unavailable.');
        }
    }
}
