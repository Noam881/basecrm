<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityOriginals;

/** Explicit migration custody of the entire opaque scalar; this never declares its business owner. */
final class MondayActivityCustody implements SourceEventPolicy, SourceEventReviewResolver
{
    public function __construct(private MondayActivityCatalog $catalog) {}

    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, array $context): void
    {
        $this->catalog->assertBatch($batch);
        $m = $this->catalog->data();
        $entry = $this->catalog->event($board->board_id, $context['metadata']['id']);
        abort_unless($entry && $identity->id === $m['identity_mapping_id'] && $board->id === $m['shards'][$entry['page_index']]['board_mapping_id']
            && SourceActivityEnvelope::json($entry['context']) === SourceActivityEnvelope::json($context)
            && $actor->hasRole('Administrator') && $actor->can('imports.manage') && $actor->can('vault.admin'), 403);
    }

    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, array $context, SourceActivityOriginals $originals): void
    {
        $this->authorize($actor, $batch, $identity, $board, $context);
        abort_unless($originals->metadata() === $context['metadata'], 409);
        // Recognized forbidden labels are blocked, without parsing or rewriting the opaque original.
        abort_if(self::prohibited($originals->data()), 422);
    }

    public static function prohibited(#[\SensitiveParameter] string $data): bool
    {
        return preg_match('/"(?:cvv|cvc|pin|track[12]|magnetic[_ -]?stripe)"\s*:/i', $data) === 1;
    }

    public function resolve(Batch $origin, Mapping $canonical, Operation $accepted): ?array
    {
        $this->catalog->assertBatch($origin);
        $entry = $this->catalog->event($canonical->board_id, $canonical->entity_id);
        if ($entry === null) {
            return null;
        }
        abort_unless($accepted->mapping_id === $canonical->id && $accepted->request_key === $entry['request_key'], 409);
        $m = $this->catalog->data();

        return ['identity_mapping_id' => $m['identity_mapping_id'], 'board_mapping_id' => $m['shards'][$entry['page_index']]['board_mapping_id'], 'context' => $entry['context']];
    }
}
