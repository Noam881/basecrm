<?php

namespace Awove\Signatures\Contracts;

/** Provider evidence is distinct from the Base application seal. No provider is selected in this release. */
interface SpecialistSigner
{
    public function configured(): bool;

    public function sign(string $frozenPdf, array $approvedContext): array;
}
