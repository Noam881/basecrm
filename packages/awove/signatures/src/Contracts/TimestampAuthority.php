<?php

namespace Awove\Signatures\Contracts;

interface TimestampAuthority
{
    public function configured(): bool;

    public function timestamp(string $sha256): array;
}
