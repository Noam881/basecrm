<?php

namespace Awove\Signatures\Contracts;

/** An actual provider must return its acceptance reference or throw; never return a development code. */
interface SmsGateway
{
    public function configured(): bool;

    public function sendCode(string $destination, string $code, string $language, string $idempotencyKey): string;
}
