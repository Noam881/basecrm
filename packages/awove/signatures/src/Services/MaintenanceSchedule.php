<?php

namespace Awove\Signatures\Services;

use Awove\Core\Modules;
use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Bounded independent round-robin lanes. Cursor claims commit before any document or mail work. */
final class MaintenanceSchedule
{
    /** @return list<string> */
    public function claim(string $lane): array
    {
        $limit = match ($lane) {
            'processing' => 25, 'reminders' => 50,
            default => throw new \InvalidArgumentException('Unknown signing maintenance lane.'),
        };
        if (! app(Modules::class)->enabled('signatures') || ($lane === 'reminders' && ! config('signatures.reminders_enabled', true))) {
            return [];
        }

        return DB::transaction(function () use ($lane, $limit) {
            DB::table('signature_maintenance_cursors')->insertOrIgnore(['lane' => $lane, 'last_request_id' => null]);
            $cursor = DB::table('signature_maintenance_cursors')->where('lane', $lane)->lockForUpdate()->first();
            $now = now();
            $cutoff = $cursor->cycle_started_at ?? $now;
            $query = $this->query($lane)->reorder('signature_requests.id');
            $ids = (clone $query)->where('signature_requests.created_at', '<=', $cutoff)
                ->when($cursor->last_request_id !== null, fn ($q) => $q->where('signature_requests.id', '>', $cursor->last_request_id))->limit($limit)->pluck('signature_requests.id')->all();
            $last = $ids === [] ? $cursor->last_request_id : end($ids);
            if (count($ids) < $limit) {
                // A fixed creation-time generation cannot chase new arrivals forever. Start the next
                // cycle only after exhausting the old one; do not claim a row twice in this batch.
                $cutoff = $now;
                $wrapped = (clone $query)->where('signature_requests.created_at', '<=', $cutoff)->whereNotIn('signature_requests.id', $ids)
                    ->limit($limit - count($ids))->pluck('signature_requests.id')->all();
                $last = $wrapped === [] ? null : end($wrapped);
                $ids = [...$ids, ...$wrapped];
            }
            DB::table('signature_maintenance_cursors')->where('lane', $lane)->update(['last_request_id' => $last, 'cycle_started_at' => $cutoff]);

            return $ids;
        });
    }

    /** Call only after acquiring the request lock; claims are candidates, never permission to act. */
    public function eligible(string $lane, string $id): bool
    {
        return app(Modules::class)->enabled('signatures') && $this->query($lane)->whereKey($id)->exists();
    }

    /** @return Builder<SignatureRequest> */
    private function query(string $lane): Builder
    {
        if ($lane === 'processing') {
            return SignatureRequest::where(function ($query) {
                // An accepted final signature remains finalizable after expiry; an unfinished sequence does not.
                $query->where('status', 'finalizing')->orWhere(fn ($q) => $q->where('status', 'in_progress')->where('expires_at', '>', now()));
            })->whereHas('acceptances')->where(fn ($q) => $q->whereNull('last_error_at')->orWhere('last_error_at', '<=', now()->subMinutes(config('signatures.processing_retry_minutes', 15))))
                ->where(fn ($q) => $q->where('status', 'finalizing')->orWhereNotNull('last_error_code')
                    ->orWhereRaw('signature_requests.revision < (SELECT COUNT(*) FROM signature_acceptances a WHERE a.request_id = signature_requests.id)'));
        }
        if ($lane !== 'reminders') {
            throw new \InvalidArgumentException('Unknown signing maintenance lane.');
        }
        $query = SignatureRequest::whereIn('status', Workflow::ACTIVE)->where('expires_at', '>', now())
            ->whereRaw("COALESCE((signature_requests.frozen_config->'policy'->>'reminders')::boolean, true)")
            ->whereExists(function ($recipient) {
                $recipient->selectRaw('1')->from('signature_recipients as p')->whereColumn('p.request_id', 'signature_requests.id')->whereIn('p.status', ['invited', 'verified'])
                    ->whereExists(fn ($d) => $d->selectRaw('1')->from('signature_deliveries as d')->whereColumn('d.recipient_id', 'p.id')->whereIn('d.kind', ['invitation', 'reminder']))
                    ->whereNotExists(fn ($d) => $d->selectRaw('1')->from('signature_deliveries as d')->whereColumn('d.recipient_id', 'p.id')->whereIn('d.kind', ['invitation', 'reminder'])->where('d.created_at', '>', now()->subHours(config('signatures.reminder_hours', 48))));
            });
        if (! config('signatures.reminders_enabled', true)) {
            $query->whereRaw('1=0');
        }

        return $query;
    }
}
