<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $attempts
 * @property int $max_attempts
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $consumed_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_sent_at
 * @property SigningSession $session
 * @property Recipient $recipient
 */
class Challenge extends UuidRecord
{
    protected $table = 'signature_challenges';

    protected $hidden = ['code_hmac', 'binding_hash', 'destination_hash'];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'max_attempts' => 'integer', 'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime', 'last_sent_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SigningSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(SigningSession::class, 'session_id');
    }

    /** @return BelongsTo<Recipient, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Recipient::class, 'recipient_id');
    }
}
