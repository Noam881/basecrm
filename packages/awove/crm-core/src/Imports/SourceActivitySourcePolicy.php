<?php

namespace Awove\Core\Imports;

/**
 * Server-registered ordinary-purpose ownership; absent policy must deny access.
 * Pin the actual approved account/internal Company/board mappings, complete membership evidence,
 * every mapped source descriptor/current Gate, and custody of the whole original scalar.
 * Explicit Vault/credential material, mixed ownership and known Marketing/Finance purpose must not
 * fall back to ordinary Core custody. Shape validation or a caller's role label proves none of this.
 */
interface SourceActivitySourcePolicy extends DocumentSourcePolicy
{
    public function authorizeActivity($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, #[\SensitiveParameter] SourceActivityOriginals $originals): void;
}
