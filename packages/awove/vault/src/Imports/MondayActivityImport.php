<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityReviewContext;
use Awove\Vault\Access;
use Awove\Vault\Models\Item;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A bounded actual HTTP page, at most100 atomic notes; never a source-body background task. */
final class MondayActivityImport
{
    public function __construct(private MondayActivityCatalog $catalog, private MondayActivityCustody $custody, private MondayActivityProgress $progress,
        private MondayActivitySource $source, private SourceEvents $events, private Ledger $ledger) {}

    public function status(Request $request): array
    {
        $this->actor($request);

        return $this->progress->run($this->catalog, function ($progress) use ($request): array {
            $this->batch($request, false);

            return $this->statusData($request, $progress);
        });
    }

    public function next(Request $request): array
    {
        $this->actor($request);
        abort_unless(DB::transactionLevel() === 0, 409);
        abort_unless(array_diff(array_keys($request->all()), ['request_key']) === [], 422);
        $key = Metadata::uuid($request->input('request_key'));

        return $this->progress->run($this->catalog, function (MondayActivityProgress $progress) use ($request, $key): array {
            $batch = $this->batch($request, true);
            $m = $this->catalog->data();
            $prior = $progress->state['jobs'][$key] ?? null;
            if ($prior !== null) {
                abort_unless($prior['actor_id'] === (int) $request->user()->id, 409);
                $page = $prior['page'];
            } else {
                abort_if(collect($progress->state['jobs'])->contains(fn ($j) => $j['state'] === 'running'), 409);
                $page = null;
                foreach ($m['shards'] as $index => $shard) {
                    if (array_diff_key(array_fill_keys($shard['event_keys'], true), $progress->state['events']) !== []) {
                        $page = $index;
                        break;
                    }
                }
                if ($page === null) {
                    return ['state' => count(array_filter($progress->state['events'], fn ($e) => $e['state'] === 'blocked')) > 0 ? 'review_required' : 'complete',
                        'accepted_in_request' => 0, 'replayed' => false, ...$this->statusData($request, $progress)];
                }
                $progress->state['jobs'][$key] = ['actor_id' => (int) $request->user()->id, 'page' => $page, 'state' => 'running', 'accepted' => 0, 'reason' => null];
                $progress->save($this->catalog);
            }
            $entries = $this->catalog->page($page)['events'];
            $baseline = $this->authorizePage($request, $batch, $page, $entries);
            $needsSource = false;
            $knownOriginals = [];
            foreach ($entries as $position => $entry) {
                $eventKey = MondayActivityCatalog::key($m['shards'][$page]['board_id'], $entry['context']['metadata']['id']);
                $saved = $progress->state['events'][$eventKey] ?? null;
                if ($saved !== null && $saved['state'] === 'blocked') {
                    continue;
                }
                $accepted = $this->reconcile($request, $batch, $page, $entry);
                if ($accepted !== null) {
                    $knownOriginals[$position] = $accepted['originals'];
                    $progress->state['events'][$eventKey] = $accepted['receipt'];
                    $progress->save($this->catalog);
                } else {
                    abort_if($saved !== null, 409);
                    $needsSource = true;
                }
            }
            if ($prior !== null && $prior['state'] !== 'running') {
                abort_if($needsSource, 409);

                return ['state' => $prior['state'], 'accepted_in_request' => $prior['accepted'], 'replayed' => true, ...$this->statusData($request, $progress)];
            }
            if ($needsSource) {
                try {
                    $rows = $this->source->fetch($request, $this->catalog, $page);
                    foreach ($knownOriginals as $position => $original) {
                        // Filter overlap is not a new identity or permission to ignore source drift.
                        MondaySourceFailure::check($rows[$position] === $original, 'source_mismatch');
                    }
                } catch (MondaySourceFailure $error) {
                    if ($error->phase === 'source_validation') {
                        $this->blockPending($progress, $page, 'source_changed');

                        return $this->settle($request, $progress, $key, $page);
                    }
                    throw $error;
                }
                unset($knownOriginals, $original);
                abort_unless($baseline === $this->authorizePage($request, $batch, $page, $entries), 409);
                foreach ($entries as $i => $entry) {
                    $this->actor($request);
                    $eventKey = $m['shards'][$page]['event_keys'][$i];
                    if (isset($progress->state['events'][$eventKey])) {
                        continue;
                    }
                    $reason = MondayActivityCustody::prohibited($rows[$i]['data']) ? 'prohibited_data' : null;
                    if ($reason === null) {
                        try {
                            $r = $this->events->preserve($request, $m['boundary'], $batch->id, $m['identity_mapping_id'], $m['shards'][$page]['board_mapping_id'],
                                $entry['request_key'], $entry['context'], $rows[$i]);
                            if ($r['state'] === 'verified') {
                                $progress->state['events'][$eventKey] = ['state' => 'verified', 'receipt_id' => (int) $r['receipt']['id'], 'item_id' => $r['item_id'], 'reason' => null];
                            } else {
                                $reason = 'conflict';
                            }
                        } catch (ValidationException) {
                            // Framing is server-owned fixedASCII; this is the native complete-note size bound, never truncation.
                            $reason = 'oversize';
                        }
                    }
                    if ($reason !== null) {
                        $progress->state['events'][$eventKey] = ['state' => 'blocked', 'receipt_id' => null, 'item_id' => null, 'reason' => $reason];
                    }
                    $this->actor($request);
                    $progress->save($this->catalog);
                }
                unset($rows);
            }

            return $this->settle($request, $progress, $key, $page);
        });
    }

    private function reconcile(Request $request, Batch $batch, int $page, array $entry): ?array
    {
        $m = $this->catalog->data();
        $board = $m['shards'][$page]['board_id'];
        $mapping = Mapping::where('boundary', $m['boundary'])->where('provider', 'monday')->where('source_account', $m['account_id'])
            ->where('board_id', $board)->where('entity_type', 'activity-event')->where('entity_id', $entry['context']['metadata']['id'])
            ->where('target_role', SourceActivityLedger::TARGET_ROLE)->where('relation_key', SourceActivityLedger::RELATION_KEY)->first();
        $operation = Operation::where('batch_id', $batch->id)->where('request_key', $entry['request_key'])->first();
        if ($mapping === null && $operation === null) {
            return null;
        }
        abort_unless($mapping && $operation && $mapping->state === 'verified' && $operation->state === 'verified' && $operation->mapping_id === $mapping->id
            && $mapping->target_type === SourceEvents::TARGET_TYPE && $operation->result_target_type === SourceEvents::TARGET_TYPE
            && $mapping->target_id === $operation->result_target_id, 409);
        // Actual decrypt/readback and current whole-context authorization precede resume/advance, never a Source refetch.
        $retained = $this->events->entry($request, $m['boundary'], $batch->id, $m['identity_mapping_id'], $m['shards'][$page]['board_mapping_id'], $entry['context']);
        abort_unless(Item::whereKey($mapping->target_id)->exists(), 409);

        return ['receipt' => ['state' => 'verified', 'receipt_id' => (int) $operation->id, 'item_id' => $mapping->target_id, 'reason' => null], 'originals' => $retained['originals']];
    }

    private function authorizePage(Request $request, Batch $batch, int $page, array $entries): array
    {
        $m = $this->catalog->data();
        $user = $this->actor($request);
        $facts = $groups = [];
        foreach ($entries as $entry) {
            // Same page/filter matches share native references. This only coalesces page preflight;
            // every individual native preserve/read still performs its complete fresh checks.
            $key = hash('sha256', SourceActivityEnvelope::json($entry['context']['evidence']));
            if (! isset($groups[$key])) {
                $review = SourceActivityReviewContext::verify($user, $batch, $m['identity_mapping_id'], $m['shards'][$page]['board_mapping_id'], $entry['context']);
                Access::authorize($user, 'create', parent: Access::parent('companies', (int) $review['identity']->target_id));
                $groups[$key] = $review;
            }
            $review = $groups[$key];
            $this->custody->authorize($user, $batch, $review['identity'], $review['board'], $entry['context']);
            $facts[$entry['request_key']] = hash('sha256', SourceActivityEnvelope::json($review['facts']));
        }
        $this->actor($request);

        return $facts;
    }

    private function batch(Request $request, bool $create): ?Batch
    {
        $m = $this->catalog->data();
        if ($create) {
            $this->ledger->start($this->actor($request), $m['boundary'], ['batch_key' => $m['batch_key'], 'provider' => 'monday', 'source_account' => $m['account_id'],
                'mapping_revision' => $m['mapping_revision'], 'code_revision' => $m['code_revision'], 'plan_revision' => $m['plan_revision']]);
        }
        $batch = Batch::find($m['batch_key']);
        if ($batch !== null) {
            $this->catalog->assertBatch($batch);
            abort_unless(! $create || $batch->state === 'open', 409);
        }

        return $batch;
    }

    private function statusData(Request $request, MondayActivityProgress $progress): array
    {
        $this->actor($request);
        $m = $this->catalog->data();
        $accepted = $this->acceptedCount($progress->state['events']);
        $blocked = count(array_filter($progress->state['events'], fn ($e) => $e['state'] === 'blocked'));
        $running = collect($progress->state['jobs'])->filter(fn ($j) => $j['state'] === 'running')->keys()->first();

        $configured = app(MondayToken::class)->configured();
        $this->actor($request);

        return ['total' => $m['total'], 'accepted' => $accepted, 'blocked' => $blocked, 'pending' => $m['total'] - $accepted - $blocked,
            'pending_request_key' => $running, 'source_configured' => $configured, 'minimum_remaining_seconds' => 45,
            'maximum_per_request' => 100, 'migration_complete' => false];
    }

    /** Counts are canonical native metadata, not claims made by the recoverable frontier file. */
    private function acceptedCount(array $savedEvents): int
    {
        $m = $this->catalog->data();
        $identity = Mapping::select(['id', 'target_id'])->findOrFail($m['identity_mapping_id']);
        $seen = [];
        Operation::where('batch_id', $m['batch_key'])->where('state', 'verified')->where('result_target_type', SourceEvents::TARGET_TYPE)
            ->select(['id', 'mapping_id', 'result_target_id', 'request_key', 'actor_id'])->chunkById(500, function ($ops) use ($m, $identity, $savedEvents, &$seen): void {
                $maps = Mapping::whereIn('id', $ops->pluck('mapping_id'))->get(['id', 'state', 'boundary', 'provider', 'source_account', 'entity_type', 'target_role', 'relation_key', 'target_type', 'target_id', 'board_id', 'entity_id'])->keyBy('id');
                $items = Item::whereIn('id', $ops->pluck('result_target_id'))->get(['id', 'installation_id', 'type', 'level', 'version', 'contact_id', 'company_id', 'created_by', 'updated_by'])->keyBy('id');
                $keys = [];
                foreach ($ops as $op) {
                    $map = $maps[$op->mapping_id] ?? null;
                    $item = $items[$op->result_target_id] ?? null;
                    abort_unless($map && $item && $map->state === 'verified' && $map->boundary === $m['boundary'] && $map->provider === 'monday' && $map->source_account === $m['account_id']
                        && $map->entity_type === 'activity-event' && $map->target_role === SourceActivityLedger::TARGET_ROLE && $map->relation_key === SourceActivityLedger::RELATION_KEY
                        && $map->target_type === SourceEvents::TARGET_TYPE && $map->target_id === $item->id && $item->installation_id === $m['installation_id']
                        && $item->type === 'note' && $item->level === 1 && $item->version === 1 && $item->contact_id === null && $item->company_id === (int) $identity->target_id
                        && $item->created_by === $op->actor_id && $item->updated_by === $op->actor_id, 409);
                    $keys[$op->id] = MondayActivityCatalog::key($map->board_id, $map->entity_id);
                }
                $locators = $this->catalog->locators(array_values($keys));
                foreach ($ops as $op) {
                    $key = $keys[$op->id];
                    $locator = $locators[$key];
                    abort_unless($locator && $locator['request_key'] === $op->request_key && ! isset($seen[$key]), 409);
                    $saved = $savedEvents[$key] ?? null;
                    abort_unless($saved === null || $saved['state'] === 'verified' && $saved['receipt_id'] === (int) $op->id && $saved['item_id'] === $items[$op->result_target_id]->id, 409);
                    $seen[$key] = true;
                }
            });
        foreach ($savedEvents as $key => $saved) {
            abort_unless($saved['state'] !== 'verified' || isset($seen[$key]), 409);
            abort_if($saved['state'] === 'blocked' && isset($seen[$key]), 409);
        }

        return count($seen);
    }

    private function blockPending(MondayActivityProgress $progress, int $page, string $reason): void
    {
        foreach ($this->catalog->data()['shards'][$page]['event_keys'] as $key) {
            $progress->state['events'][$key] ??= ['state' => 'blocked', 'receipt_id' => null, 'item_id' => null, 'reason' => $reason];
        }
    }

    private function settle(Request $request, MondayActivityProgress $progress, string $key, int $page): array
    {
        $eventKeys = $this->catalog->data()['shards'][$page]['event_keys'];
        $states = array_intersect_key($progress->state['events'], array_flip($eventKeys));
        abort_unless(count($states) === count($eventKeys), 409);
        $blocked = array_values(array_filter($states, fn ($e) => $e['state'] === 'blocked'));
        $state = $blocked === [] ? 'verified' : 'review_required';
        $accepted = count($states) - count($blocked);
        $progress->state['jobs'][$key] = [...$progress->state['jobs'][$key], 'state' => $state, 'accepted' => $accepted, 'reason' => $blocked[0]['reason'] ?? null];
        $this->actor($request);
        $progress->save($this->catalog);

        return ['state' => $state, 'accepted_in_request' => $accepted, 'replayed' => false,
            ...($blocked === [] ? [] : ['blocked_reason' => $blocked[0]['reason']]), ...$this->statusData($request, $progress)];
    }

    private function actor(Request $request)
    {
        ImportWindow::require($request);
        $user = Access::actor($request->user());
        abort_unless($user->hasRole('Administrator') && $user->can('imports.manage') && $user->can('vault.admin') && $user->can('vault.create') && $user->can('vault.read'), 403);

        return $user;
    }
}
