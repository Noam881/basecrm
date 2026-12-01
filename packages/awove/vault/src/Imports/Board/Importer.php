<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Operation;
use Awove\Vault\Imports\MondayToken;
use Awove\Vault\Models\BoardAssetTransfer;
use Illuminate\Http\Request;

/** Server-selected two-phase interactive import; stable scope UUIDs reconcile before any refetch. */
final class Importer
{
    public function __construct(private Context $context, private Ledger $ledger, private Notes $notes, private Source $source, private Assets $assets) {}

    public function status(Request $request): array
    {
        $this->context->actor($request);
        $plan = Plan::load();
        $this->authorize($request, $plan);
        $accepted = 0;
        $pending = null;
        $reconcile = false;
        foreach ($plan->data['threads'] as $thread) {
            $op = Operation::where('batch_id', $plan->data['batch_key'])->where('request_key', $thread['request_key'])->first();
            if ($op && $op->state === 'verified') {
                $meta = $this->notes->metadata($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $plan->source($thread));
                abort_unless($op->result_target_type === Notes::TARGET_TYPE && $op->mapping_id === $meta['mapping_id'], 409);
                $accepted++;
            } else {
                $pending ??= $thread['request_key'];
                $reconcile = $reconcile || $op !== null;
            }
        }
        $totalAssets = 0;
        $filePending = null;
        $filesAccepted = 0;
        foreach ($plan->data['threads'] as $thread) {
            foreach ($thread['assets'] as $asset) {
                $totalAssets++;
                $row = BoardAssetTransfer::where('request_key', $asset['request_key'])->first();
                if ($row && $row->state === 'committed') {
                    abort_unless($row->plan_hash === $plan->hash, 409);
                    $visible = $this->assets->metadata($request, $row->thread_mapping_id);
                    abort_unless(in_array($row->id, array_column($visible, 'transfer_id'), true), 409);
                    $filesAccepted++;
                } else {
                    $filePending ??= $asset['request_key'];
                    $reconcile = $reconcile || $row && in_array($row->state, ['reserved', 'cleaned'], true);
                }
            }
        }
        $configured = app(MondayToken::class)->configured();
        $this->context->actor($request);

        return ['threads_total' => count($plan->data['threads']), 'threads_accepted' => $accepted, 'asset_total' => $totalAssets,
            'assets_accepted' => $filesAccepted, 'pending_thread_request_key' => $pending, 'pending_asset_request_key' => $filePending,
            'reconciliation_required' => (bool) $reconcile, 'source_configured' => $configured, 'minimum_remaining_seconds' => 85, 'migration_complete' => false];
    }

    public function nextThread(Request $request): array
    {
        $this->context->actor($request, true);
        abort_unless(array_diff(array_keys($request->all()), ['request_key']) === [], 422);
        $key = Metadata::uuid($request->input('request_key'));
        $plan = Plan::load();
        $thread = $this->byKey($plan, $key, false)[0];
        $this->start($request, $plan);
        $op = Operation::where('batch_id', $plan->data['batch_key'])->where('request_key', $key)->first();
        if ($op !== null) {
            if ($op->state !== 'verified') {
                return ['state' => 'reconciliation-required', 'replayed' => false, ...$this->status($request)];
            }
            $this->notes->entry($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $plan->source($thread)->data);

            return ['state' => 'verified', 'replayed' => true, ...$this->status($request)];
        }
        abort_unless($this->status($request)['pending_thread_request_key'] === $key, 409);
        $dto = $plan->source($thread);
        $authorize = fn () => $this->context->require($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $dto);
        $original = $this->source->thread($request, $plan, $thread, $authorize);
        $result = $this->notes->preserve($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $key, $dto->data, $original);

        return ['state' => $result['state'] === 'verified' ? 'verified' : 'reconciliation-required', 'replayed' => false, ...$this->status($request)];
    }

    public function nextAsset(Request $request): array
    {
        $this->context->actor($request, true);
        abort_unless(array_diff(array_keys($request->all()), ['request_key']) === [], 422);
        $key = Metadata::uuid($request->input('request_key'));
        $plan = Plan::load();
        [$thread, $asset] = $this->byKey($plan, $key, true);
        $this->start($request, $plan);
        $prior = BoardAssetTransfer::where('request_key', $key)->first();
        abort_unless($prior !== null || $this->status($request)['pending_asset_request_key'] === $key, 409);
        $result = $this->assets->retain($request, $plan, $thread, $asset);

        return [...$result, ...$this->status($request)];
    }

    private function byKey(Plan $plan, string $key, bool $asset): array
    {
        foreach ($plan->data['threads'] as $thread) {
            if (! $asset && $thread['request_key'] === $key) {
                return [$thread, null];
            }
            if ($asset) {
                foreach ($thread['assets'] as $entry) {
                    if ($entry['request_key'] === $key) {
                        return [$thread, $entry];
                    }
                }
            }
        }
        abort(403);
    }

    private function start(Request $request, Plan $plan): void
    {
        $this->ledger->start($this->context->actor($request, true), $plan->data['boundary'], ['batch_key' => $plan->data['batch_key'], 'provider' => 'monday', 'source_account' => $plan->data['account_id'],
            'mapping_revision' => $plan->data['mapping_revision'], 'code_revision' => $plan->data['code_revision'], 'plan_revision' => $plan->data['plan_revision']]);
        $this->authorize($request, $plan);
    }

    private function authorize(Request $request, Plan $plan): void
    {
        // Before a new batch exists, ordinary metadata Gates and exact catalog configuration still apply.
        if (Batch::whereKey($plan->data['batch_key'])->exists()) {
            foreach ($plan->data['threads'] as $thread) {
                $this->context->require($request, $plan->data['boundary'], $plan->data['batch_key'], $plan->data['identity_mapping_id'], $plan->source($thread));
            }
        }
        $plan->assertCurrent();
        $this->context->actor($request);
    }
}
