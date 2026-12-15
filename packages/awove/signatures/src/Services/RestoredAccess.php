<?php

namespace Awove\Signatures\Services;

use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Support\Facades\DB;

/** Recovery only: revoke restored bearer authority while retaining every agreement and acceptance. */
final class RestoredAccess
{
    /** @return array{affected_requests:int,invitations:int,sessions:int,challenges:int,deliveries:int} */
    public function invalidate(?int $actorId = null): array
    {
        abort_unless(app()->runningInConsole(), 403);
        $counts = ['affected_requests' => 0, 'invitations' => 0, 'sessions' => 0, 'challenges' => 0, 'deliveries' => 0];
        $tables = ['invitations' => 'signature_invitations', 'sessions' => 'signature_sessions', 'challenges' => 'signature_challenges'];
        $requests = SignatureRequest::where(function ($query) use ($tables) {
            foreach ($tables as $table) {
                $query->orWhereExists(fn ($q) => $q->selectRaw('1')->from($table)->whereColumn($table.'.request_id', 'signature_requests.id')->whereNull('revoked_at'));
            }
            $query->orWhereExists(fn ($q) => $q->selectRaw('1')->from('signature_deliveries')->whereColumn('signature_deliveries.request_id', 'signature_requests.id')->whereIn('status', ['pending', 'retry', 'sending']));
        });
        foreach ($requests->select('id')->lazyById(100) as $record) {
            $changed = DB::transaction(function () use ($record, $actorId, $tables) {
                $request = SignatureRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
                $changed = [];
                foreach ($tables as $key => $table) {
                    $changed[$key] = DB::table($table)->where('request_id', $request->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                }
                $changed['deliveries'] = DB::table('signature_deliveries')->where('request_id', $request->id)->whereIn('status', ['pending', 'retry', 'sending'])
                    ->update(['status' => 'suppressed', 'secret_payload' => null, 'lease_token' => null, 'lease_expires_at' => null]);
                if (array_sum($changed) > 0) {
                    app(Evidence::class)->append($request, 'auth_reset_after_restore', $changed, actor: $actorId);
                }

                return $changed;
            });
            if (array_sum($changed) > 0) {
                $counts['affected_requests']++;
                foreach ($changed as $key => $value) {
                    $counts[$key] += $value;
                }
            }
        }

        return $counts;
    }
}
