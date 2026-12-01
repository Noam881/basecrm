<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Mapping;

/** Explicit protected whole-thread custody; never an ordinary-purpose or unknown default permit. */
interface Policy
{
    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source): void;

    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source, #[\SensitiveParameter] array $original): void;
}
