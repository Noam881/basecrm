<?php

namespace Awove\Core\Imports;

/** Explicit trusted code only. No installation/HTTP registrations or wildcard host defaults. */
interface ExternalDocumentProvider
{
    public function hosts(): array;

    public function authorizeRoute(#[\SensitiveParameter] string $url): void;
}
