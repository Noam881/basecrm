<?php

namespace Awove\Finance\History;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityIdentity;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivityReviewContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Protected exact activity originals, not invoices, payments, source columns or customer actions. */
final class SourceEvents
{
    public function __construct(private SourceActivityLedger $canonical, private Ledger $ledger, private SourceEventSources $sources) {}

    public function preserve($actor, string $boundary, string $batchId, int $identityId, int $boardId, string $requestKey, #[SensitiveParameter] array $context, #[SensitiveParameter] array $payload): array
    {
        abort_unless(DB::transactionLevel() === 0, 409, 'Financial activity imports require their own transaction.');
        $context = SourceActivityReviewContext::validate($context);
        $originals = SourceActivityOriginals::from($payload);
        abort_unless($originals->metadata() === $context['metadata'], 422, 'Source activity metadata changed.');
        $requestKey = Metadata::uuid($requestKey);

        return $this->guarded(fn () => DB::transaction(function () use ($actor, $boundary, $batchId, $identityId, $boardId, $requestKey, $context, $originals): array {
            [$user, $batch] = $this->writeActor($actor, $boundary, $batchId);
            $review = $this->review($user, $batch, $identityId, $boardId, $context, true);
            $identity = SourceActivityReviewContext::identity($batch, $review['board'], $context);
            $mapping = $this->canonical->assertCustody($batch, $identity, 'finance.history-record', true);
            $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context)->authorizeOriginal($user, $batch, $review['identity'], $review['board'], $context, $originals);
            $facts = $this->digest('context', [$review['facts']]);
            $sourceHash = $this->digest('source', [$identity->versioned(), $identityId, $boardId, $context, $facts, SourceActivityEnvelope::encode($originals)]);
            $existing = $mapping?->target_id === null ? null : $this->retained($user, $batch, $identity, $mapping);
            $prior = Operation::where('batch_id', $batchId)->where('request_key', $requestKey)->first();
            if ($prior?->state === 'verified') {
                abort_unless($existing && $prior->mapping_id === $mapping->id && hash_equals($prior->source_fingerprint, $sourceHash)
                    && $prior->result_target_type === 'finance.history-record' && $prior->result_target_id === (string) $existing['record']->id
                    && hash_equals($prior->result_fingerprint, $existing['fingerprint']), 409, 'Financial activity replay changed.');
                $receipt = $this->ledger->finish($user, $boundary, $prior->id, $requestKey,
                    ['state' => 'verified', 'target_type' => 'finance.history-record', 'target_id' => (string) $existing['record']->id, 'result_fingerprint' => $existing['fingerprint']]);
            } else {
                $receipt = $this->canonical->claim($user, $boundary, $batchId, $identity, 'finance.history-record', ['request_key' => $requestKey, 'revision' => 1,
                    'source_fingerprint' => $sourceHash, 'target_fingerprint' => $existing['fingerprint'] ?? null, 'previous_receipt_id' => null]);
            }
            if ($receipt['state'] !== 'claimed') {
                if ($receipt['state'] === 'verified') {
                    abort_unless($existing !== null, 409, 'Financial activity needs reconciliation.');
                    $this->entry($user, $existing['record']->id);
                    $this->writeActor($user, $boundary, $batchId);
                }

                return ['state' => $receipt['state'], 'record_id' => $receipt['state'] === 'verified' ? $existing['record']->id : null, 'receipt' => $receipt];
            }
            $stored = ['schema' => 1, 'source_event' => true, 'identity_mapping_id' => $identityId, 'board_mapping_id' => $boardId,
                'context' => $context, 'context_fingerprint' => $facts, 'originals' => SourceActivityEnvelope::encode($originals)];
            $record = Record::create(['kind' => 'reference', 'placement' => 'unresolved', 'owner_id' => null, 'operation_id' => $receipt['id'], 'created_by' => $user->id, 'created_at' => now()]);
            $entry = Entry::create(['record_id' => $record->id, 'entry_kind' => 'facts', 'family_key' => $this->digest('family', [$identity->family()]), 'source_revision' => 1,
                'previous_entry_id' => null, 'parent_entry_id' => null, 'source_mapping_id' => $receipt['mapping_id'], 'operation_id' => $receipt['id'], 'payload' => $stored, 'created_at' => now()]);
            $record->refresh();
            $entry->refresh();
            abort_unless(hash_equals($this->digest('payload', [$stored]), $this->digest('payload', [$entry->payload])), 409, 'Financial activity write changed.');
            [$user] = $this->writeActor($user, $boundary, $batchId);
            $fresh = $this->review($user, $batch, $identityId, $boardId, $context, true);
            abort_unless(hash_equals($facts, $this->digest('context', [$fresh['facts']])), 409, 'Financial activity references changed.');
            $fingerprint = $this->fingerprint($record, $entry);
            $finished = $this->ledger->finish($user, $boundary, $receipt['id'], $requestKey,
                ['state' => 'verified', 'target_type' => 'finance.history-record', 'target_id' => (string) $record->id, 'result_fingerprint' => $fingerprint]);
            abort_unless($finished['state'] === 'verified', 409, 'Financial activity needs reconciliation.');
            $readback = $this->entry($user, $record->id);
            abort_unless(SourceActivityEnvelope::json($readback['originals']) === SourceActivityEnvelope::json($originals->original()), 409, 'Financial activity readback changed.');
            $this->writeActor($user, $boundary, $batchId);

            return ['state' => 'verified', 'record_id' => $record->id, 'receipt' => $finished];
        }));
    }

    /** Explicit protected original reader; never used by generic Finance tables or initial page props. */
    public function entry($actor, int $recordId): array
    {
        return $this->guarded(fn () => $this->readOriginal($actor, $recordId));
    }

    private function readOriginal($actor, int $recordId): array
    {
        $user = $this->actor($actor);
        $record = Record::findOrFail($recordId);
        $operation = Operation::findOrFail($record->operation_id);
        $batch = Batch::findOrFail($operation->batch_id);
        $mapping = Mapping::findOrFail($operation->mapping_id);
        abort_unless($mapping->entity_type === 'activity-event' && $mapping->target_role === SourceActivityLedger::TARGET_ROLE
            && $mapping->relation_key === SourceActivityLedger::RELATION_KEY, 404);
        $identity = SourceActivityIdentity::from(['boundary' => $batch->boundary, 'provider' => $batch->provider, 'source_account' => $batch->source_account,
            'board_id' => $mapping->board_id, 'event_id' => $mapping->entity_id, 'revision' => 1]);
        $retained = $this->retained($user, $batch, $identity, $mapping);
        abort_unless($retained['record']->id === $recordId, 409, 'Financial activity target changed.');
        $entry = $retained['entry'];
        $d = $entry->payload;
        $context = SourceActivityReviewContext::validate($d['context']);
        $originals = SourceActivityEnvelope::decode($d['originals']);
        $originals->assertIdentity($identity);
        $sourceHash = $this->digest('source', [$identity->versioned(), $d['identity_mapping_id'], $d['board_mapping_id'], $context, $d['context_fingerprint'], SourceActivityEnvelope::encode($originals)]);
        abort_unless($originals->metadata() === $context['metadata'] && hash_equals($operation->source_fingerprint, $sourceHash)
            && $entry->family_key === $this->digest('family', [$identity->family()]), 409, 'Financial activity original changed.');
        $review = $this->review($user, $batch, $d['identity_mapping_id'], $d['board_mapping_id'], $context);
        $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context)->authorizeOriginal($user, $batch, $review['identity'], $review['board'], $context, $originals);
        $fresh = $this->review($this->actor($actor), $batch, $d['identity_mapping_id'], $d['board_mapping_id'], $context);
        abort_unless(hash_equals($d['context_fingerprint'], $this->digest('context', [$fresh['facts']]))
            && hash_equals($retained['fingerprint'], $this->fingerprint($record->fresh(), $entry->fresh())), 409, 'Financial activity references changed.');
        $canonical = $this->canonical->assertCustody($batch, $identity, 'finance.history-record');
        $accepted = $operation->fresh();
        abort_unless($canonical && $canonical->id === $mapping->id && $canonical->state === 'verified' && $canonical->target_id === (string) $recordId
            && $accepted && $accepted->state === 'verified' && $accepted->mapping_id === $canonical->id && $accepted->result_target_type === 'finance.history-record'
            && $accepted->result_target_id === (string) $recordId && hash_equals($accepted->source_fingerprint, $sourceHash)
            && hash_equals($accepted->result_fingerprint, $retained['fingerprint']), 409, 'Financial activity canonical receipt changed.');
        $this->actor($actor);

        return ['schema' => 1, 'custodian' => 'finance', 'provider' => $batch->provider, 'account_id' => $batch->source_account,
            'board_id' => $mapping->board_id, 'context' => $context, 'originals' => $originals->original()];
    }

    public function export($actor, int $recordId): StreamedResponse
    {
        $this->entry($actor, $recordId);

        return response()->streamDownload(function () use ($actor, $recordId): void {
            // A previously built response is not authority: recheck immediately before the first byte.
            $original = $this->entry($actor, $recordId);
            echo json_encode($original, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        }, 'Source activity - Finance review.json', ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Cross-target custody and current reference Gates precede selection of the original payload. */
    private function retained($actor, Batch $batch, SourceActivityIdentity $identity, Mapping $mapping): array
    {
        $user = $this->actor($actor);
        $canonical = $this->canonical->assertCustody($batch, $identity, 'finance.history-record');
        abort_unless($canonical && $canonical->id === $mapping->id && $mapping->state === 'verified' && is_string($mapping->target_id)
            && ctype_digit($mapping->target_id) && (string) (int) $mapping->target_id === $mapping->target_id, 409, 'Financial activity mapping changed.');
        $record = Record::findOrFail((int) $mapping->target_id);
        abort_unless($record->kind === 'reference' && $record->placement === 'unresolved' && $record->owner_id === null && ! $record->identities()->exists(), 409, 'Financial activity placement changed.');
        $operation = Operation::findOrFail($record->operation_id);
        abort_unless($operation->mapping_id === $mapping->id && $operation->state === 'verified' && $operation->result_target_type === 'finance.history-record'
            && $operation->result_target_id === (string) $record->id, 409, 'Financial activity receipt changed.');
        $originalBatch = Batch::findOrFail($operation->batch_id);
        abort_unless($originalBatch->boundary === $batch->boundary && $originalBatch->provider === $batch->provider && $originalBatch->source_account === $batch->source_account,
            409, 'Financial activity receipt account changed.');
        $query = $record->entries();
        abort_unless((clone $query)->count() === 1, 409, 'Financial activity provenance changed.');
        $meta = (clone $query)->select(['id', 'record_id', 'entry_kind', 'source_revision', 'source_mapping_id', 'operation_id', 'parent_entry_id', 'previous_entry_id'])
            ->selectRaw("payload->'context' AS review_context, payload->>'identity_mapping_id' AS identity_id, payload->>'board_mapping_id' AS board_id, payload->>'context_fingerprint' AS context_fingerprint")->sole();
        $context = json_decode($meta->getAttribute('review_context'), true, 64, JSON_THROW_ON_ERROR);
        abort_unless(is_array($context), 409, 'Financial activity context changed.');
        $context = SourceActivityReviewContext::validate($context);
        foreach (['identity_id', 'board_id'] as $key) {
            $value = $meta->getAttribute($key);
            abort_unless(is_string($value) && ctype_digit($value) && (string) (int) $value === $value && (int) $value > 0, 409, 'Financial activity context changed.');
        }
        $review = $this->review($user, $batch, (int) $meta->getAttribute('identity_id'), (int) $meta->getAttribute('board_id'), $context);
        abort_unless(SourceActivityReviewContext::identity($batch, $review['board'], $context)->versioned() === $identity->versioned()
            && $meta->entry_kind === 'facts' && $meta->source_revision === 1 && $meta->source_mapping_id === $mapping->id && $meta->operation_id === $operation->id
            && $meta->parent_entry_id === null && $meta->previous_entry_id === null && is_string($meta->getAttribute('context_fingerprint'))
            && hash_equals($meta->getAttribute('context_fingerprint'), $this->digest('context', [$review['facts']])), 409, 'Financial activity context changed.');
        $entry = Entry::findOrFail($meta->id);
        $d = $entry->payload;
        $keys = ['schema', 'source_event', 'identity_mapping_id', 'board_mapping_id', 'context', 'context_fingerprint', 'originals'];
        abort_unless(array_diff(array_keys($d), $keys) === [] && array_diff($keys, array_keys($d)) === [] && $d['schema'] === 1 && $d['source_event'] === true
            && $d['identity_mapping_id'] === (int) $meta->getAttribute('identity_id') && $d['board_mapping_id'] === (int) $meta->getAttribute('board_id')
            && SourceActivityEnvelope::json($d['context']) === SourceActivityEnvelope::json($context) && $d['context_fingerprint'] === $meta->getAttribute('context_fingerprint'), 409, 'Financial activity payload changed.');
        $fingerprint = $this->fingerprint($record, $entry);
        abort_unless(hash_equals($operation->result_fingerprint, $fingerprint), 409, 'Financial activity provenance changed.');

        return compact('record', 'entry', 'fingerprint');
    }

    private function review($actor, Batch $batch, int $identityId, int $boardId, #[SensitiveParameter] array $context, bool $lock = false): array
    {
        $user = $this->actor($actor);
        abort_unless(hash_equals(Runtime::current()['boundary'], $batch->boundary), 409, 'Financial activity runtime changed.');
        $review = SourceActivityReviewContext::verify($user, $batch, $identityId, $boardId, $context, $lock);
        $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context);

        return $review;
    }

    private function actor($actor)
    {
        $user = Access::actor($actor);
        abort_unless($user->can('imports.manage') && $user->can('finance.history.view.all') && $user->can('leads.view.all') && $user->can('identities.view.all'), 403);

        return $user;
    }

    private function writeActor($actor, string $boundary, string $batchId): array
    {
        $user = Access::actor($this->actor($actor), true);
        abort_unless(hash_equals(Runtime::current()['boundary'], Metadata::digest($boundary)), 409, 'Financial activity runtime changed.');
        $batch = Batch::lockForUpdate()->findOrFail(Metadata::uuid($batchId));
        abort_unless($batch->boundary === $boundary && $batch->state === 'open', 409, 'Financial activity batch is unavailable.');

        return [$user, $batch];
    }

    private function guarded(\Closure $work): array
    {
        try {
            return $work();
        } catch (AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            throw new \RuntimeException('Financial activity original could not be retained or read safely.');
        }
    }

    private function fingerprint(Record $record, Entry $entry): string
    {
        return $this->digest('target', [$record->getAttributes(), $entry->getAttributes(), $entry->payload]);
    }

    private function digest(string $purpose, #[SensitiveParameter] array $values): string
    {
        return hash_hmac('sha256', "finance-source-event:v1:$purpose\0".SourceActivityEnvelope::json($values), app('encrypter')->getKey());
    }
}
