<?php

namespace Awove\Signatures\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

abstract class ImmutableUuidRecord extends ImmutableRecord
{
    use HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;
}
