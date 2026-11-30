<?php

namespace Awove\Vault\Imports;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Only bounded source diagnostics; never retain response bodies or underlying exceptions. */
final class MondaySourceFailure extends HttpException
{
    private function __construct(public readonly string $phase, public readonly string $category, int $status)
    {
        parent::__construct($status, 'Vault source import unavailable.');
    }

    public static function transport(string $category): ?self
    {
        return match ($category) {
            'network_error', 'http_error', 'authentication_failed', 'access_denied', 'api_error',
            'version_mismatch', 'invalid_response', 'response_too_large' => new self('source_query', $category, 502),
            'rate_limited' => new self('source_query', $category, 429),
            // Local private token/configuration failures remain normal fail-closed Vault errors.
            default => null,
        };
    }

    public static function check(bool $valid, string $category): void
    {
        if (! in_array($category, ['source_mismatch', 'prohibited_data'], true)) {
            throw new \InvalidArgumentException('Unsupported source diagnostic.');
        }
        if (! $valid) {
            throw new self('source_validation', $category, 422);
        }
    }
}
