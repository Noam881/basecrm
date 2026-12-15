<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $id
 * @property int $signing_order
 * @property bool $is_business_countersigner
 * @property bool $required
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $signed_at
 * @property CarbonImmutable|null $declined_at
 * @property SignatureRequest $request
 * @property Acceptance|null $acceptance
 */
class Recipient extends UuidRecord
{
    protected $table = 'signature_recipients';

    protected function casts(): array
    {
        return ['signing_order' => 'integer', 'required' => 'boolean', 'is_business_countersigner' => 'boolean',
            'verified_at' => 'immutable_datetime', 'signed_at' => 'immutable_datetime', 'declined_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SignatureRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class, 'request_id');
    }

    /** @return HasOne<Acceptance, $this> */
    public function acceptance(): HasOne
    {
        return $this->hasOne(Acceptance::class, 'recipient_id');
    }
}
