<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $size_bytes
 * @property int $revision
 * @property array<string,mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property SignatureRequest|null $request
 * @property TemplateVersion|null $templateVersion
 */
class Artifact extends ImmutableUuidRecord
{
    protected $table = 'signature_artifacts';

    protected $hidden = ['path', 'disk', 'metadata'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'revision' => 'integer', 'metadata' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SignatureRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class, 'request_id');
    }

    /** @return BelongsTo<TemplateVersion, $this> */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(TemplateVersion::class, 'template_version_id');
    }
}
