<?php

namespace Awove\Core\Imports;

/**
 * Server-only ordinary-purpose ownership. Pin the approved account/Company/board mapping descriptors,
 * not merely their role labels: a generic Ledger receipt cannot establish business ownership.
 * Never register an unknown or protected credential board as an ordinary source.
 */
interface BoardDiscussionSourcePolicy extends DocumentSourcePolicy
{
    public function authorizeDiscussion($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, #[\SensitiveParameter] array $payload): void;
}
