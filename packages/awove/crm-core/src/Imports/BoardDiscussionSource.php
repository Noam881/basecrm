<?php

namespace Awove\Core\Imports;

/** Genuine board provenance. There is deliberately no Item, column, Lead or customer selector. */
final class BoardDiscussionSource
{
    public static function validate(array $input): array
    {
        $keys = ['role', 'entity_type', 'source_id', 'source_parent_id', 'source_board_mapping_id', 'kind', 'post_id',
            'reply_id', 'thread_mapping_id', 'access_scope', 'review_flags', 'discussion_revision', 'discussion_digest',
            'author', 'source_created_at', 'source_updated_at'];
        $input += ['discussion_digest' => null];
        Metadata::exact($input, $keys);
        $generated = $input['kind'] === 'generated-board-discussion';
        abort_unless($generated || $input['kind'] === 'board-discussion-attachment', 422, 'Invalid board discussion source.');
        Metadata::token($input['role']);
        foreach (['source_id', 'source_parent_id', 'post_id'] as $key) {
            Metadata::opaque($input[$key]);
        }
        abort_unless($input['entity_type'] === ($generated ? 'board-post' : 'asset')
            && is_int($input['source_board_mapping_id']) && $input['source_board_mapping_id'] > 0
            && $input['access_scope'] === 'import-review' && $input['discussion_revision'] === 1
            && is_array($input['review_flags']) && array_is_list($input['review_flags']) && count($input['review_flags']) <= 20
            && in_array('source_board_discussion_purpose_unresolved', $input['review_flags'], true), 422, 'Board discussions require protected import review.');
        foreach ($input['review_flags'] as $flag) {
            Metadata::opaque($flag, 64);
        }
        abort_unless(count(array_unique($input['review_flags'])) === count($input['review_flags']), 422, 'Invalid board discussion review flags.');
        Metadata::digest($input['discussion_digest'], true);
        if ($generated) {
            abort_unless($input['source_id'] === $input['post_id'] && $input['reply_id'] === null && $input['thread_mapping_id'] === null,
                422, 'Invalid board discussion thread.');
        } else {
            abort_unless(is_int($input['thread_mapping_id']) && $input['thread_mapping_id'] > 0 && $input['discussion_digest'] === null,
                422, 'A retained board discussion is required.');
            if ($input['reply_id'] !== null) {
                Metadata::opaque($input['reply_id']);
            }
        }
        $attribution = LegacyPayload::validate('source-created', ['body_html' => null, ...array_intersect_key($input,
            array_flip(['author', 'source_created_at', 'source_updated_at']))]);
        foreach (['author', 'source_created_at', 'source_updated_at'] as $key) {
            $input[$key] = $attribution[$key];
        }
        $ordered = [];
        foreach ($keys as $key) {
            $ordered[$key] = $input[$key];
        }

        return $ordered;
    }
}
