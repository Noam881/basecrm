<?php

namespace Awove\Core\Imports;

use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Lead;
use Illuminate\Support\Facades\Gate;
use SensitiveParameter;

/** Metadata and current Core Gates only. Each custodian still owns its module ACL and raw-purpose policy. */
final class SourceActivityReviewContext
{
    private const MAP_FIELDS = ['id', 'boundary', 'provider', 'source_account', 'board_id', 'entity_type', 'entity_id', 'target_role', 'relation_key', 'target_type', 'target_id', 'state'];

    public static function validate(#[SensitiveParameter] array $input): array
    {
        $keys = ['role', 'revision', 'whole_owner', 'review_flags', 'metadata', 'evidence'];
        abort_unless(array_diff(array_keys($input), $keys) === [] && array_diff($keys, array_keys($input)) === [], 422, 'Invalid source activity review context.');
        abort_unless(is_string($input['role']) && strlen($input['role']) <= 64 && preg_match('/^[a-z][a-z0-9-]*$/D', $input['role']) === 1
            && $input['revision'] === 1 && in_array($input['whole_owner'], ['unknown', 'core', 'finance', 'marketing', 'vault', 'mixed'], true)
            && is_array($input['metadata']) && is_array($input['evidence']) && is_array($input['review_flags']) && array_is_list($input['review_flags'])
            && count($input['review_flags']) <= 20
            && in_array('source_activity_review_required', $input['review_flags'], true), 422, 'Invalid source activity review context.');
        foreach ($input['review_flags'] as $flag) {
            abort_unless(is_string($flag) && strlen($flag) <= 64 && preg_match('/^[A-Za-z0-9_-]+$/D', $flag) === 1, 422, 'Invalid source activity review flag.');
        }
        abort_unless(count(array_unique($input['review_flags'], SORT_STRING)) === count($input['review_flags']), 422, 'Invalid source activity review flag.');
        $metadata = SourceActivityOriginals::from(['metadata' => $input['metadata'], 'data' => ''])->metadata();

        return [...$input, 'metadata' => $metadata, 'evidence' => SourceActivityEvidence::validate($input['evidence'])];
    }

    public static function identity(Batch $batch, Mapping $board, #[SensitiveParameter] array $context): SourceActivityIdentity
    {
        abort_unless($context['metadata']['account_id'] === $batch->source_account, 409, 'Source activity account changed.');

        return SourceActivityIdentity::from(['boundary' => $batch->boundary, 'provider' => $batch->provider, 'source_account' => $batch->source_account,
            'board_id' => $board->board_id, 'event_id' => $context['metadata']['id'], 'revision' => $context['revision']]);
    }

    /** Returns stable facts for the owning module's fingerprint, never inferred customer placement. */
    public static function verify($actor, Batch $batch, int $identityId, int $boardId, #[SensitiveParameter] array $context, bool $lock = false): array
    {
        $context = self::validate($context);
        $ids = array_values(array_unique([$identityId, $boardId, ...SourceActivityEvidence::mappingIds($context['evidence'])]));
        sort($ids);
        $maps = Mapping::whereIn('id', $ids)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        abort_unless($identityId > 0 && $boardId > 0 && $maps->count() === count($ids), 409, 'Verified source activity context is required.');
        foreach ($maps as $map) {
            abort_unless($map->boundary === $batch->boundary && $map->provider === $batch->provider && $map->source_account === $batch->source_account
                && $map->state === 'verified' && is_string($map->target_id) && ctype_digit($map->target_id) && (string) (int) $map->target_id === $map->target_id && (int) $map->target_id > 0
                && Operation::where('mapping_id', $map->id)->where('state', 'verified')->where('result_target_type', $map->target_type)->where('result_target_id', $map->target_id)->exists(), 409, 'Source activity context changed.');
        }
        $identity = $maps[$identityId];
        $board = $maps[$boardId];
        abort_unless($identity->board_id === 'account' && $identity->entity_type === 'account' && $identity->entity_id === $batch->source_account
            && $identity->target_role === 'internal-company' && $identity->target_type === 'core.company' && $board->entity_type === 'board'
            && $board->board_id === $board->entity_id && $board->target_role === 'internal-board-context' && $board->target_type === 'core.company'
            && $board->target_id === $identity->target_id, 409, 'A verified internal Company and actual Board are required.');
        self::identity($batch, $board, $context);
        $facts = [];
        $descriptors = [['board_id' => 'account', 'entity_type' => 'account', 'source_id' => $batch->source_account, 'mapping_id' => $identityId],
            ['board_id' => $board->board_id, 'entity_type' => 'board', 'source_id' => $board->entity_id, 'mapping_id' => $boardId],
            ...array_map(fn ($m) => ['board_id' => $m['board_id'], 'entity_type' => 'item', 'source_id' => $m['item_id'], 'mapping_id' => $m['mapping_id']], $context['evidence']['provider_matches']),
            ...$context['evidence']['interpreted_references']];
        foreach ($descriptors as $entry) {
            if ($entry['mapping_id'] === null) {
                continue;
            }
            $map = $maps[$entry['mapping_id']];
            abort_unless($map->board_id === $entry['board_id'] && $map->entity_type === $entry['entity_type'] && $map->entity_id === $entry['source_id'], 409, 'Source activity reference changed.');
            $target = match ($map->target_type) {
                'core.lead' => Lead::findOrFail((int) $map->target_id), 'core.contact' => Contact::findOrFail((int) $map->target_id),
                'core.company' => Company::findOrFail((int) $map->target_id), default => abort(409, 'Unsupported source activity reference.'),
            };
            Gate::forUser($actor)->authorize('view', $target);
            $association = $target instanceof Lead ? ['contact_id' => $target->contact_id, 'company_id' => $target->company_id]
                : ($target instanceof Contact ? ['company_id' => $target->getAttribute('company_id')] : []);
            // A Lead's Contact can belong to a different Company from the Lead itself.
            if ($target instanceof Lead && $target->contact_id !== null) {
                $association['contact_company_id'] = Contact::findOrFail($target->contact_id)->getAttribute('company_id');
            }
            foreach ($association as $key => $id) {
                if ($id !== null) {
                    Gate::forUser($actor)->authorize('view', ($key === 'contact_id' ? Contact::class : Company::class)::findOrFail($id));
                }
            }
            $facts[$map->id] = [$map->only(self::MAP_FIELDS), $association];
        }
        ksort($facts);

        return ['identity' => $identity, 'board' => $board, 'facts' => $facts];
    }
}
