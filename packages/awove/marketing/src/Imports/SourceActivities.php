<?php

namespace Awove\Marketing\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivityReviewContext;
use Awove\Core\Models\Company;
use Awove\Core\Modules;
use Awove\Marketing\Access;
use Awove\Marketing\Models\History;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Exact Marketing event originals, independent of attribution, source cells and native CRM actions. */
class SourceActivities
{
    public const KIND = 'source-activity';

    public function __construct(private Ledger $ledger, private SourceActivityLedger $canonical, private SourceActivitySources $sources) {}

    public function authorizeSource($actor, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context): void
    {
        $this->context($actor, $boundary, $batchId, $identityId, $boardId, $context, true);
    }

    public function preserve($actor, string $boundary, string $batchId, int $identityId, int $boardId, string $requestKey, #[SensitiveParameter] array $context, #[SensitiveParameter] array $payload): array
    {
        abort_unless(DB::transactionLevel() === 0, 409, 'Marketing activity retention requires a committed transaction boundary.');
        Metadata::uuid($requestKey);
        $context = SourceActivityReviewContext::validate($context);
        $originals = SourceActivityOriginals::from($payload);
        abort_unless($originals->metadata() === $context['metadata'], 422, 'Marketing source activity metadata changed.');
        try {
            return DB::transaction(function () use ($actor, $boundary, $batchId, $identityId, $boardId, $requestKey, $context, $originals): array {
                $c = $this->context($actor, $boundary, $batchId, $identityId, $boardId, $context, true, true);
                $this->rawPolicy($c, $context, $originals, 'preserve');
                $c = $this->context($actor, $boundary, $batchId, $identityId, $boardId, $context, true, true);
                $fingerprint = $this->sourceFingerprint($c, $context, $originals);
                $retained = $c['canonical']?->target_id;
                if ($retained !== null) {
                    $this->entry($actor, (int) $c['identity']->target_id, $this->id($retained));
                }
                $prior = Operation::where('batch_id', $batchId)->where('request_key', $requestKey)->first();
                if ($prior?->state === 'verified') {
                    abort_unless($c['canonical'] && $prior->mapping_id === $c['canonical']->id && $prior->source_fingerprint === $fingerprint
                        && $prior->result_target_type === 'marketing.history' && $prior->result_target_id === $retained, 409, 'Marketing activity replay changed.');
                    $history = History::findOrFail($this->id($retained));
                    $receipt = $this->ledger->finish($c['user'], $boundary, $prior->id, $requestKey,
                        ['state' => 'verified', 'target_type' => 'marketing.history', 'target_id' => (string) $history->id, 'result_fingerprint' => $this->fingerprint($history)]);
                } else {
                    $receipt = $this->canonical->claim($c['user'], $boundary, $batchId, $c['event'], 'marketing.history',
                        ['request_key' => $requestKey, 'revision' => 1, 'source_fingerprint' => $fingerprint,
                            'target_fingerprint' => $retained === null ? null : $this->fingerprint(History::findOrFail($this->id($retained))), 'previous_receipt_id' => null]);
                    if ($receipt['state'] === 'claimed') {
                        Company::lockForUpdate()->findOrFail($this->id($c['identity']->target_id));
                        $history = History::create(['kind' => self::KIND, 'record_id' => $this->id($c['identity']->target_id), 'actor_id' => $c['user']->id,
                            'event' => 'source.activity-retained', 'version' => (int) History::where('kind', self::KIND)->where('record_id', $c['identity']->target_id)->max('version') + 1,
                            'details' => ['schema' => 1, 'identity_mapping_id' => $identityId, 'board_mapping_id' => $boardId, 'source_mapping_id' => $receipt['mapping_id'],
                                'operation_id' => $receipt['id'], 'source_context' => $context, 'envelope' => SourceActivityEnvelope::encode($originals)]]);
                        $history->refresh();
                        $receipt = $this->ledger->finish($c['user'], $boundary, $receipt['id'], $requestKey,
                            ['state' => 'verified', 'target_type' => 'marketing.history', 'target_id' => (string) $history->id, 'result_fingerprint' => $this->fingerprint($history)]);
                    }
                }
                if ($receipt['state'] !== 'verified') {
                    return ['state' => $receipt['state'], 'history_id' => null];
                }
                $historyId = $this->id($receipt['target']['id']);
                $this->entry($actor, $this->id($c['identity']->target_id), $historyId);
                $after = $this->context($actor, $boundary, $batchId, $identityId, $boardId, $context, true, true);
                abort_unless(hash_equals($fingerprint, $this->sourceFingerprint($after, $context, $originals)), 409, 'Marketing activity references changed.');
                $this->finished($receipt['id'], History::findOrFail($historyId), $fingerprint);

                return ['state' => 'verified', 'history_id' => $historyId, 'receipt_id' => $receipt['id']];
            });
        } catch (AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            throw new \RuntimeException('Marketing activity original could not be retained safely.');
        }
    }

    /** Metadata-only projection precedes canonical custody; encoded originals are not selected here. */
    private function metadataQuery(int $companyId)
    {
        return History::where('kind', self::KIND)->where('record_id', $companyId)
            ->select(['id', 'kind', 'record_id', 'actor_id', 'event', 'version', 'created_at'])
            ->selectRaw("details->'source_context' AS activity_context, details->>'identity_mapping_id' AS identity_mapping_id, details->>'board_mapping_id' AS board_mapping_id, details->>'source_mapping_id' AS source_mapping_id, details->>'operation_id' AS operation_id");
    }

    public function page($actor, int $companyId, ?int $before = null): array
    {
        return $this->readSafely(fn (): array => $this->readPage($actor, $companyId, $before));
    }

    private function readPage($actor, int $companyId, ?int $before): array
    {
        $this->company($actor, $companyId);
        abort_unless($before === null || $before > 0, 422);
        $rows = $this->metadataQuery($companyId)->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit(11)->get();
        $more = $rows->count() > 10;
        $entries = [];
        foreach ($rows->take(10) as $row) {
            $c = $this->readContext($actor, $companyId, $row);
            $this->entry($actor, $companyId, $row->id);
            $m = $c['context']['metadata'];
            $entries[] = ['id' => $row->id, 'event_code' => $m['event'], 'entity_code' => $m['entity'], 'source_timestamp_ticks' => $m['created_at'],
                'source_author_id' => $m['user_id'], 'source_id' => $m['id'], 'board_id' => $c['board']->board_id,
                'review_flags' => $c['context']['review_flags'], 'whole_owner' => $c['context']['whole_owner'],
                'download_url' => '/marketing/companies/'.$companyId.'/source-activities/'.$row->id.'/download'];
        }

        return ['entries' => $entries, 'next_before' => $more ? $rows->take(10)->last()->id : null];
    }

    /** Explicit protected original read; never call from generic serialization or initial page props. */
    public function entry($actor, int $companyId, int $historyId): array
    {
        return $this->readSafely(fn (): array => $this->readEntry($actor, $companyId, $historyId));
    }

    private function readEntry($actor, int $companyId, int $historyId): array
    {
        $this->company($actor, $companyId);
        $row = $this->metadataQuery($companyId)->findOrFail($historyId);
        $c = $this->readContext($actor, $companyId, $row);
        $history = History::where('kind', self::KIND)->where('record_id', $companyId)->findOrFail($historyId);
        $d = $history->details;
        $keys = ['schema', 'identity_mapping_id', 'board_mapping_id', 'source_mapping_id', 'operation_id', 'source_context', 'envelope'];
        abort_unless(is_array($d) && array_diff(array_keys($d), $keys) === [] && array_diff($keys, array_keys($d)) === [], 409, 'Marketing activity original changed.');
        abort_unless($d['schema'] === 1 && SourceActivityEnvelope::json($d['source_context']) === SourceActivityEnvelope::json($c['context']), 409, 'Marketing activity original changed.');
        $originals = SourceActivityEnvelope::decode($d['envelope']);
        abort_unless($originals->metadata() === $c['context']['metadata'], 409, 'Marketing activity metadata changed.');
        $this->finished($c['operation']->id, $history, $this->sourceFingerprint($c, $c['context'], $originals));
        $this->rawPolicy($c, $c['context'], $originals, 'read');
        $after = $this->context($actor, $c['batch']->boundary, $c['batch']->id, $d['identity_mapping_id'], $d['board_mapping_id'], $c['context'], false);
        $this->finished($c['operation']->id, $history->fresh(), $this->sourceFingerprint($after, $c['context'], $originals));

        return ['provider' => $c['batch']->provider, 'account_id' => $c['batch']->source_account, 'board_id' => $c['board']->board_id,
            'source' => $c['context'], 'originals' => $originals->original()];
    }

    public function download($actor, int $companyId, int $historyId): StreamedResponse
    {
        return $this->readSafely(fn (): StreamedResponse => $this->downloadResponse($actor, $companyId, $historyId));
    }

    private function downloadResponse($actor, int $companyId, int $historyId): StreamedResponse
    {
        $this->company($actor, $companyId);
        $this->readContext($actor, $companyId, $this->metadataQuery($companyId)->findOrFail($historyId));

        return response()->streamDownload(function () use ($actor, $companyId, $historyId): void {
            $original = $this->entry($actor, $companyId, $historyId);
            echo SourceActivityOriginals::EXPORT_HEADER.json_encode($original, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        }, 'Marketing source activity - import review.txt', ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function readContext($actor, int $companyId, #[SensitiveParameter] History $row): array
    {
        $context = json_decode($row->getAttribute('activity_context'), true, 64, JSON_THROW_ON_ERROR);
        $op = Operation::findOrFail($this->id($row->getAttribute('operation_id')));
        $batch = Batch::findOrFail($op->batch_id);
        $c = $this->context($actor, $batch->boundary, $batch->id, $this->id($row->getAttribute('identity_mapping_id')), $this->id($row->getAttribute('board_mapping_id')), $context, false);
        abort_unless($c['identity']->target_id === (string) $companyId && $c['canonical'] && $c['canonical']->id === $this->id($row->getAttribute('source_mapping_id'))
            && $c['canonical']->state === 'verified' && $c['canonical']->target_type === 'marketing.history' && $c['canonical']->target_id === (string) $row->id
            && $op->mapping_id === $c['canonical']->id && $op->state === 'verified' && $op->result_target_type === 'marketing.history' && $op->result_target_id === (string) $row->id, 409, 'Marketing activity receipt changed.');

        return [...$c, 'operation' => $op, 'context' => SourceActivityReviewContext::validate($context)];
    }

    private function context($actor, string $boundary, string $batchId, int $identityId, int $boardId, #[SensitiveParameter] array $context, bool $write, bool $lock = false): array
    {
        $user = $this->actor($actor, $write);
        $context = SourceActivityReviewContext::validate($context);
        abort_unless(in_array($context['whole_owner'], ['unknown', 'marketing'], true) && hash_equals(Runtime::current()['boundary'], Metadata::digest($boundary)), 403, 'Marketing activity custody changed.');
        $batch = Batch::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail(Metadata::uuid($batchId));
        abort_unless($batch->boundary === $boundary && (! $write || $batch->state === 'open'), 409, 'Marketing import batch changed.');
        $event = SourceActivityReviewContext::identity($batch, Mapping::findOrFail($boardId), $context);
        $canonical = $this->canonical->assertCustody($batch, $event, 'marketing.history', $lock);
        $review = SourceActivityReviewContext::verify($user, $batch, $identityId, $boardId, $context, $lock);
        abort_unless($event->versioned() === SourceActivityReviewContext::identity($batch, $review['board'], $context)->versioned(), 409, 'Marketing activity board changed.');
        $this->sources->policy($user, $batch, $review['identity'], $review['board'], $context, $write ? 'preserve' : 'read');
        $fresh = SourceActivityReviewContext::verify($this->actor($actor, $write), $batch, $identityId, $boardId, $context, $lock);
        abort_unless(SourceActivityEnvelope::json($fresh['facts']) === SourceActivityEnvelope::json($review['facts']), 409, 'Marketing activity references changed.');
        $canonical = $this->canonical->assertCustody($batch, $event, 'marketing.history', $lock);

        return [...$review, 'user' => $this->actor($actor, $write), 'batch' => $batch, 'event' => $event, 'canonical' => $canonical];
    }

    private function rawPolicy(#[SensitiveParameter] array $c, #[SensitiveParameter] array $context, #[SensitiveParameter] SourceActivityOriginals $originals, string $operation): void
    {
        $policy = $this->sources->policy($c['user'], $c['batch'], $c['identity'], $c['board'], $context, $operation);
        $policy->authorizeOriginal($c['user'], $c['batch'], $c['identity'], $c['board'], $context, $originals, $operation);
    }

    private function actor($actor, bool $write = false)
    {
        $user = Access::actor($actor);
        abort_unless($user->hasVerifiedEmail() && $user->can('imports.manage') && $user->can('marketing.attribution.view')
            && (! $write || $user->can('marketing.attribution.edit')) && $user->can('leads.view.all') && $user->can('identities.view.all') && app(Modules::class)->enabled('sales'), 403);

        return $user;
    }

    private function company($actor, int $companyId): void
    {
        Gate::forUser($this->actor($actor))->authorize('view', Company::findOrFail($companyId));
    }

    private function sourceFingerprint(#[SensitiveParameter] array $c, #[SensitiveParameter] array $context, #[SensitiveParameter] SourceActivityOriginals $originals): string
    {
        return $this->digest('source', [$c['event']->versioned(), $context, $c['facts'], SourceActivityEnvelope::encode($originals)]);
    }

    private function fingerprint(#[SensitiveParameter] History $history): string
    {
        return $this->digest('target', $history->getAttributes());
    }

    private function finished(int $operationId, #[SensitiveParameter] History $history, string $sourceFingerprint): void
    {
        $op = Operation::findOrFail($operationId);
        $map = Mapping::findOrFail($op->mapping_id);
        abort_unless($op->state === 'verified' && $map->state === 'verified' && $map->target_type === 'marketing.history' && $map->target_id === (string) $history->id
            && $op->result_target_type === 'marketing.history' && $op->result_target_id === (string) $history->id
            && hash_equals($op->source_fingerprint, $sourceFingerprint) && hash_equals($op->result_fingerprint, $this->fingerprint($history)), 409, 'Marketing activity integrity changed.');
    }

    private function digest(string $purpose, #[SensitiveParameter] array $value): string
    {
        return hash_hmac('sha256', 'marketing-source-activity:v1:'.$purpose."\0".SourceActivityEnvelope::json($value), app('encrypter')->getKey());
    }

    private function id(mixed $id): int
    {
        abort_unless(is_string($id) && ctype_digit($id) && (string) (int) $id === $id && (int) $id > 0, 409, 'Marketing activity identity changed.');

        return (int) $id;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function readSafely(#[SensitiveParameter] \Closure $work): mixed
    {
        try {
            return $work();
        } catch (AuthorizationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            throw new \RuntimeException('Marketing activity original could not be read safely.');
        }
    }
}
