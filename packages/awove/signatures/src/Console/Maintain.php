<?php

namespace Awove\Signatures\Console;

use Awove\Core\Modules;
use Awove\Signatures\Access;
use Awove\Signatures\Jobs\SendDelivery;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Services\Finalization;
use Awove\Signatures\Services\MaintenanceSchedule;
use Awove\Signatures\Services\Workflow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Maintain extends Command
{
    protected $signature = 'signatures:maintain {--dry-run : Counts only; no messages or transitions}';

    protected $description = 'Resume bounded signature outbox/finalization, expiry and configured reminders';

    public function handle(): int
    {
        if (! app(Modules::class)->enabled('signatures')) {
            $this->info('Signatures is disabled. No signing activity or reminders were started.');

            return self::SUCCESS;
        }
        $summary = ['pending_deliveries' => Delivery::whereIn('status', ['pending', 'retry'])->count(),
            'processing_issues' => SignatureRequest::whereNotNull('last_error_code')->count(),
            'expired_pending' => SignatureRequest::whereIn('status', ['draft', ...Workflow::ACTIVE])->where('expires_at', '<=', now())->count(),
            'retention_review_due' => SignatureRequest::where('retention_until', '<=', now())->where('legal_hold', false)->count()];
        if (! $this->option('dry-run')) {
            foreach (SignatureRequest::whereIn('status', ['draft', ...Workflow::ACTIVE])->where('expires_at', '<=', now())->limit(50)->pluck('id') as $id) {
                try {
                    app(Workflow::class)->stop(null, $id, 'expired');
                } catch (HttpException) { /* Another worker finished it. */
                }
            }
            $schedule = app(MaintenanceSchedule::class);
            foreach ($schedule->claim('processing') as $id) {
                DB::transaction(function () use ($id, $schedule) {
                    $r = SignatureRequest::whereKey($id)->lockForUpdate()->first();
                    if ($r && $schedule->eligible('processing', $id)) {
                        app(Finalization::class)->advance($id);
                    }
                });
            }
            foreach ($schedule->claim('reminders') as $id) {
                DB::transaction(function () use ($id, $schedule) {
                    $r = SignatureRequest::whereKey($id)->lockForUpdate()->first();
                    if (! $r || ! $schedule->eligible('reminders', $id) || ! config('signatures.reminders_enabled', true) || ! ($r->frozen_config['policy']['reminders'] ?? true) || ! in_array($r->status, Workflow::ACTIVE) || $r->expires_at->isPast()) {
                        return;
                    }
                    $p = Recipient::where('request_id', $id)->whereIn('status', ['invited', 'verified'])->first();
                    if (! $p) {
                        return;
                    }
                    $last = Delivery::where('recipient_id', $p->id)->whereIn('kind', ['invitation', 'reminder'])->latest('created_at')->first();
                    if ($last && $last->created_at->lte(now()->subHours(config('signatures.reminder_hours', 48)))) {
                        $user = config('auth.providers.users.model')::find($r->created_by);
                        if ($user && Access::can($user, 'remind', $r)) {
                            app(Workflow::class)->remind($user, $id);
                        }
                    }
                });
            }
            foreach (Delivery::where(fn ($q) => $q
                ->where(fn ($pending) => $pending->whereIn('status', ['pending', 'retry'])->where(fn ($due) => $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())))
                ->orWhere(fn ($sending) => $sending->where('status', 'sending')->where(fn ($lease) => $lease->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()))))
                ->orderBy('created_at')->orderBy('id')->limit(100)->pluck('id') as $id) {
                SendDelivery::dispatch($id);
            }
        }
        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));
        $this->info('Retained documents are never automatically deleted. Review retention and legal holds separately.');

        return self::SUCCESS;
    }
}
