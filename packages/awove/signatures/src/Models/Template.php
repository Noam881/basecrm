<?php

namespace Awove\Signatures\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $version
 * @property int|null $current_version_id
 * @property CarbonImmutable|null $archived_at
 * @property TemplateVersion|null $currentVersion
 */
class Template extends Model
{
    protected $table = 'signature_templates';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'archived_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<TemplateVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(TemplateVersion::class, 'current_version_id');
    }

    /** @return HasMany<TemplateVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(TemplateVersion::class, 'template_id')->orderByDesc('version');
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Archive signature templates instead of deleting retained versions.'));
    }
}
