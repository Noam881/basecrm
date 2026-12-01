<?php

namespace Awove\Finance\History;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityOriginals;
use SensitiveParameter;

/** Server-owned Finance custody, never inferred from an API filter match or caller role. */
interface SourceEventPolicy
{
    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context): void;

    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, #[SensitiveParameter] array $context, SourceActivityOriginals $originals): void;
}
