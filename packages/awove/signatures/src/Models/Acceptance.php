<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property array<string,mixed> $fields
 * @property array<string,mixed> $receipt
 * @property CarbonImmutable $accepted_at
 * @property CarbonImmutable $created_at
 * @property SignatureRequest $request
 * @property Recipient $recipient
 * @property Artifact $artifact
 */
class Acceptance extends ImmutableUuidRecord
{
    protected $table = 'signature_acceptances';

    protected $hidden = ['fields', 'receipt', 'seal'];

    protected function casts(): array
    {
        return ['fields' => 'encrypted:array', 'receipt' => 'encrypted:array', 'accepted_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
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

    /** @return BelongsTo<Artifact, $this> */
    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class, 'artifact_id');
    }
}
