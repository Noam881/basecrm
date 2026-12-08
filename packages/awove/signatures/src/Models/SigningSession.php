<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $request_version
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_seen_at
 * @property SignatureRequest $request
 * @property Recipient $recipient
 * @property Invitation|null $invitation
 */
class SigningSession extends UuidRecord
{
    protected $table = 'signature_sessions';

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['request_version' => 'integer', 'expires_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime', 'last_seen_at' => 'immutable_datetime'];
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

    /** @return BelongsTo<Invitation, $this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class, 'invitation_id');
    }
}
