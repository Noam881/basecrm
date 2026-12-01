<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Vault\Imports\MondayActivityCustody;

/** Exact reviewed pending-custody catalog, never a generic unknown-source policy. */
final class CatalogPolicy implements Policy
{
    public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source): void
    {
        $plan = Plan::load();
        $d = $plan->data;
        abort_unless($batch->id === $d['batch_key'] && $batch->boundary === $d['boundary'] && $batch->provider === $d['provider']
            && $batch->source_account === $d['account_id'] && $batch->code_revision === $d['code_revision']
            && $batch->mapping_revision === $d['mapping_revision'] && $batch->plan_revision === $d['plan_revision']
            && $identity->id === $d['identity_mapping_id'] && $board->id === $d['board_mapping_id']
            && $identity->target_id === (string) $d['company_id'] && $board->target_id === (string) $d['company_id']
            && $board->board_id === $d['board_id'] && SourceActivityEnvelope::json($source->data) === SourceActivityEnvelope::json($plan->source($plan->thread($source->data['post_id']))->data), 403);
    }

    public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source, #[\SensitiveParameter] array $original): void
    {
        $this->authorize($actor, $batch, $identity, $board, $source);
        $plan = Plan::load();
        $expected = $plan->thread($source->data['post_id'])['metadata'];
        abort_unless($original['board_id'] === $plan->data['board_id'] && SourceActivityEnvelope::json(self::metadata($original['post'])) === SourceActivityEnvelope::json(self::metadata($expected)), 409);
        foreach ([$original['post'], ...$original['post']['replies']] as $entry) {
            abort_unless($entry['body'] === null || is_string($entry['body']), 422);
            abort_if(is_string($entry['body']) && MondayActivityCustody::prohibited($entry['body']), 422);
        }
    }

    public static function metadata(#[\SensitiveParameter] array $post): array
    {
        $replies = array_map(fn ($r) => array_intersect_key($r, array_flip(['id', 'creator_id', 'created_at', 'updated_at', 'assets'])), $post['replies']);
        usort($replies, fn ($a, $b) => strcmp($a['id'], $b['id']));

        // Metadata evidence proves membership, not an earlier reply position. The complete
        // runtime body passes independently preserve and compare the true observed list order.
        return array_intersect_key($post, array_flip(['id', 'item_id', 'creator_id', 'created_at', 'updated_at', 'assets'])) + ['replies' => $replies];
    }
}
