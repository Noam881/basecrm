<?php

namespace Awove\Signatures\Services;

final class Retention
{
    public static function minimum(string $documentType): int
    {
        $minimum = config('signatures.minimum_retention_years.'.$documentType);
        if (! is_int($minimum) || $minimum < 1 || $minimum > 100) {
            throw new \RuntimeException('A reviewed retention policy is required for this document type.');
        }

        return $minimum;
    }
}
