<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityOriginals;
use SensitiveParameter;

/** Server-owned permission for the entire opaque original, never inferred from provider matches. */
interface SourceEventPolicy
{
    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context): void;

    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context, SourceActivityOriginals $originals): void;
}
