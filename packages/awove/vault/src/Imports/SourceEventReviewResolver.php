<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;

/** Installation-owned metadata only. Never decrypt a note to discover its authorization context. */
interface SourceEventReviewResolver
{
    /**
     * Resolve this exact accepted canonical receipt from reviewed server metadata, or return null.
     *
     * @return array{identity_mapping_id: int, board_mapping_id: int, context: array}|null
     */
    public function resolve(Batch $origin, Mapping $canonical, Operation $accepted): ?array;
}
