<?php

namespace Awove\Signatures\Services;

use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Support\Facades\DB;

final class Evidence
{
    /** Caller holds the request lock. Deliberately excludes tokens, codes and document bodies. */
    public function append(SignatureRequest $request, string $event, array $details = [], ?string $recipient = null, ?int $actor = null, array $technical = [], string $result = 'success'): EvidenceEvent
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Evidence requires a request transaction.');
        }
        SignatureRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

        return EvidenceEvent::create([
            'request_id' => $request->id, 'recipient_id' => $recipient, 'actor_id' => $actor,
            'sequence' => 1 + (int) EvidenceEvent::where('request_id', $request->id)->max('sequence'),
            'event' => $event, 'result' => $result, 'details' => $details,
            'technical_context' => array_intersect_key($technical, array_flip(['ip', 'user_agent'])), 'event_at' => now(),
        ]);
    }
}
