<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $version
 * @property array<int,array<string,mixed>> $fields
 * @property array<int,array<string,mixed>> $roles
 * @property array<string,mixed> $policy
 * @property array<string,mixed> $readiness
 * @property int $retention_years
 * @property bool $requires_specialist
 * @property bool $requires_timestamp
 * @property CarbonImmutable $created_at
 * @property Template $template
 * @property Artifact $artifact
 */
class TemplateVersion extends ImmutableRecord
{
    protected $table = 'signature_template_versions';

    protected function casts(): array
    {
        return ['version' => 'integer', 'fields' => 'array', 'roles' => 'array', 'policy' => 'array', 'readiness' => 'array',
            'retention_years' => 'integer', 'requires_specialist' => 'boolean', 'requires_timestamp' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class, 'template_id');
    }

    /** @return BelongsTo<Artifact, $this> */
    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class, 'artifact_id');
    }
}
