<?php

namespace Awove\Signatures\Providers;

use Awove\Signatures\Contracts\SmsGateway;

final class UnavailableSms implements SmsGateway
{
    public function configured(): bool
    {
        return false;
    }

    public function sendCode(string $destination, string $code, string $language, string $idempotencyKey): string
    {
        throw new \RuntimeException('The required SMS provider is not configured. Email is not a fallback.');
    }
}
