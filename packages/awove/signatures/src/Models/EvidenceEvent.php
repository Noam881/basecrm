<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $sequence
 * @property array<string,mixed>|null $details
 * @property array<string,mixed>|null $technical_context
 * @property CarbonImmutable $event_at
 * @property CarbonImmutable $created_at
 * @property SignatureRequest $request
 * @property Recipient|null $recipient
 */
class EvidenceEvent extends ImmutableRecord
{
    protected $table = 'signature_evidence_events';

    protected $hidden = ['technical_context'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'details' => 'array', 'technical_context' => 'encrypted:array',
            'event_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SignatureRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class, 'request_id');
    }

    /** @return BelongsTo<Recipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Recipient::class, 'recipient_id');
    }
}
