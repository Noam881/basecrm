<?php

namespace Awove\Marketing\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityOriginals;
use SensitiveParameter;

/** Server-owned Marketing custody; pin actual account/Company/Board, complete evidence and raw purpose. */
interface SourceActivityPolicy
{
    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context, string $operation): void;

    /** Reject credentials, explicit Vault material and another module's whole-original custody. */
    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context, #[SensitiveParameter] SourceActivityOriginals $originals, string $operation): void;
}
