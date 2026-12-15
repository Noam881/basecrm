<?php

namespace Awove\Signatures\Models;

use Illuminate\Database\Eloquent\Model;

/** Corrections are new records. PostgreSQL also rejects UPDATE/DELETE. */
abstract class ImmutableRecord extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(function (Model $model): void {
            $model->setAttribute('created_at', $model->getAttribute('created_at') ?? now());
        });
        static::updating(fn () => throw new \LogicException('Signature originals and evidence are immutable.'));
        static::deleting(fn () => throw new \LogicException('Signature originals and evidence are retained.'));
    }
}
