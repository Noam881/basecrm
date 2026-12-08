<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property array<string,mixed>|null $secret_payload
 * @property array<string,mixed>|null $payload
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $bounced_at
 * @property CarbonImmutable|null $failed_at
 * @property SignatureRequest $request
 * @property Recipient $recipient
 */
class Delivery extends UuidRecord
{
    protected $table = 'signature_deliveries';

    protected $hidden = ['secret_payload', 'lease_token'];

    protected function casts(): array
    {
        return ['secret_payload' => 'encrypted:array', 'payload' => 'array', 'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime', 'lease_expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime',
            'bounced_at' => 'immutable_datetime', 'failed_at' => 'immutable_datetime'];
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
