<?php

namespace Awove\Core\Imports;

use InvalidArgumentException;
use SensitiveParameter;

/** Genuine board/event provenance for protected import review, never Item/comment attribution or a target selector. */
final class SourceActivitySource
{
    public static function validate(#[SensitiveParameter] array $input): array
    {
        $keys = ['role', 'entity_type', 'source_id', 'source_parent_id', 'source_board_mapping_id', 'kind',
            'access_scope', 'review_flags', 'activity_revision', 'activity_digest', 'metadata', 'evidence'];
        $input += ['activity_digest' => null];
        self::need(array_diff(array_keys($input), $keys) === [] && array_diff($keys, array_keys($input)) === []);
        self::need(is_string($input['role']) && strlen($input['role']) <= 64 && preg_match('/^[a-z][a-z0-9-]*$/D', $input['role']) === 1
            && $input['entity_type'] === 'activity-event' && $input['kind'] === 'generated-source-activity'
            && $input['access_scope'] === 'import-review' && $input['activity_revision'] === 1
            && is_int($input['source_board_mapping_id']) && $input['source_board_mapping_id'] > 0
            && is_array($input['metadata']) && is_array($input['evidence'])
            && is_array($input['review_flags']) && array_is_list($input['review_flags']) && count($input['review_flags']) <= 20
            && in_array('source_activity_review_required', $input['review_flags'], true));
        self::need($input['activity_digest'] === null || is_string($input['activity_digest']) && preg_match('/^[a-f0-9]{64}$/D', $input['activity_digest']) === 1);
        try {
            $id = SourceActivityIdentity::opaqueId($input['source_id']);
            $board = SourceActivityIdentity::opaqueId($input['source_parent_id']);
            $flags = [];
            foreach ($input['review_flags'] as $flag) {
                $flags[] = SourceActivityIdentity::opaqueId($flag);
                self::need(strlen($flag) <= 64);
            }
            $metadata = SourceActivityOriginals::from(['metadata' => $input['metadata'], 'data' => ''])->metadata();
        } catch (InvalidArgumentException) {
            self::invalid();
        }
        self::need(count(array_unique($flags, SORT_STRING)) === count($flags) && $metadata['id'] === $id);

        return ['role' => $input['role'], 'entity_type' => 'activity-event', 'source_id' => $id, 'source_parent_id' => $board,
            'source_board_mapping_id' => $input['source_board_mapping_id'], 'kind' => 'generated-source-activity',
            'access_scope' => 'import-review', 'review_flags' => $flags, 'activity_revision' => 1,
            'activity_digest' => $input['activity_digest'], 'metadata' => $metadata, 'evidence' => SourceActivityEvidence::validate($input['evidence'])];
    }

    private static function need(bool $ok): void
    {
        if (! $ok) {
            self::invalid();
        }
    }

    private static function invalid(): never
    {
        abort(422, 'Invalid source activity source.');
    }
}
