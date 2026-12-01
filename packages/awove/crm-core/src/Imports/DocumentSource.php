<?php

namespace Awove\Core\Imports;

/** Exact bounded provenance, never a URL/body/credential container or a caller's target identity. */
final readonly class DocumentSource
{
    private const KEYS = ['role', 'entity_type', 'source_id', 'source_parent_id', 'source_item_mapping_id', 'kind', 'column_id', 'source_index',
        'update_id', 'reply_id', 'history_mapping_id', 'author', 'source_created_at', 'source_updated_at'];

    private function __construct(public array $data) {}

    /** The journal's legacy column is a Mapping FK; board sources never masquerade as Item metadata. */
    public function contextMappingId(): int
    {
        if ($this->isExternal()) {
            return $this->data['item_mapping_id'];
        }

        return $this->data[$this->usesBoardContext() ? 'source_board_mapping_id' : 'source_item_mapping_id'];
    }

    public function isExternal(): bool
    {
        return $this->data['kind'] === 'external-document';
    }

    public function isBoardDiscussion(): bool
    {
        return in_array($this->data['kind'], ['generated-board-discussion', 'board-discussion-attachment'], true);
    }

    public function isSourceActivity(): bool
    {
        return $this->data['kind'] === 'generated-source-activity';
    }

    public function usesBoardContext(): bool
    {
        return $this->isBoardDiscussion() || $this->isSourceActivity();
    }

    public static function from(#[\SensitiveParameter] array $input): self
    {
        if (($input['kind'] ?? null) === 'external-document') {
            return new self(ExternalDocumentSource::from($input)->data);
        }
        if (($input['kind'] ?? null) === 'generated-source-activity') {
            return new self(SourceActivitySource::validate($input));
        }
        if (in_array($input['kind'] ?? null, ['generated-board-discussion', 'board-discussion-attachment'], true)) {
            return new self(BoardDiscussionSource::validate($input));
        }
        $reference = ($input['kind'] ?? null) === 'generated-reference';
        $generatedHistory = ($input['kind'] ?? null) === 'generated-history';
        $generatedDocument = ($input['kind'] ?? null) === 'generated-document';
        $keys = $reference ? [...self::KEYS, 'parent_item_id', 'reference_revision', 'review_flags', 'reference_columns', 'reference_digest']
            : ($generatedHistory ? [...self::KEYS, 'reply_to_document_mapping_id'] : ($generatedDocument ? [...self::KEYS,
                'parent_item_id', 'parent_board_id', 'parent_item_mapping_id', 'object_id', 'file_id', 'access_scope', 'review_flags', 'document_revision', 'document_digest'] : self::KEYS));
        if ($reference) {
            $input += ['reference_digest' => null];
        }
        if ($generatedDocument) {
            $input += ['document_digest' => null];
        }
        Metadata::exact($input, $keys);
        if ($reference) {
            abort_unless($input['entity_type'] === 'item' && $input['source_id'] === $input['source_parent_id']
                && is_int($input['reference_revision']) && $input['reference_revision'] >= 1 && $input['reference_revision'] <= 1000000
                && is_array($input['review_flags']) && array_is_list($input['review_flags']) && count($input['review_flags']) <= 20, 422, 'Invalid generated reference.');
            abort_unless(is_array($input['reference_columns']) && array_is_list($input['reference_columns']) && count($input['reference_columns']) <= 250 && count(array_unique($input['reference_columns'])) === count($input['reference_columns']), 422, 'Invalid generated reference.');
            foreach ($input['reference_columns'] as $column) {
                Metadata::opaque($column);
            }
            Metadata::digest($input['reference_digest'], true);
            if ($input['parent_item_id'] !== null) {
                $input['parent_item_id'] = Metadata::opaque($input['parent_item_id']);
            }
            foreach ($input['review_flags'] as $flag) {
                Metadata::opaque($flag, 64);
            }
            abort_unless(count(array_unique($input['review_flags'])) === count($input['review_flags']), 422, 'Invalid generated reference.');
        }
        $input['role'] = Metadata::token($input['role']);
        abort_unless(in_array($input['entity_type'], $reference ? ['item'] : ($generatedHistory ? ['update', 'reply'] : ($generatedDocument ? ['workdoc', 'item-description'] : ['asset', 'workdoc'])), true)
            && in_array($input['kind'], ['file-column', 'item-assets-all', 'update', 'reply', 'generated-reference', 'generated-history', 'generated-document'], true), 422, 'Invalid document source context.');
        foreach (['source_id', 'source_parent_id'] as $key) {
            $input[$key] = Metadata::opaque($input[$key]);
        }
        foreach (['column_id', 'update_id', 'reply_id'] as $key) {
            if ($input[$key] !== null) {
                $input[$key] = Metadata::opaque($input[$key]);
            }
        }
        abort_unless(is_int($input['source_item_mapping_id']) && $input['source_item_mapping_id'] > 0
            && ($input['history_mapping_id'] === null || is_int($input['history_mapping_id']) && $input['history_mapping_id'] > 0)
            && ($input['source_index'] === null || is_int($input['source_index']) && $input['source_index'] >= 0 && $input['source_index'] <= 1000000), 422, 'Invalid document source context.');
        $history = in_array($input['kind'], ['update', 'reply'], true);
        if ($generatedDocument) {
            abort_unless($input['history_mapping_id'] === null && $input['update_id'] === null && $input['reply_id'] === null
                && $input['column_id'] !== null && $input['source_index'] === null && $input['document_revision'] === 1
                && in_array($input['access_scope'], ['profile', 'import-review'], true)
                && is_array($input['review_flags']) && array_is_list($input['review_flags']) && count($input['review_flags']) <= 20, 422, 'Invalid generated document association.');
            Metadata::digest($input['document_digest'], true);
            foreach ($input['review_flags'] as $flag) {
                Metadata::opaque($flag, 64);
            }
            abort_unless(count(array_unique($input['review_flags'])) === count($input['review_flags']), 422, 'Invalid generated document review flags.');
            abort_unless($input['access_scope'] !== 'import-review' || in_array('source_document_purpose_unresolved', $input['review_flags'], true), 422, 'Unclassified documents require a review flag.');
            if ($input['parent_item_id'] !== null) {
                Metadata::opaque($input['parent_item_id']);
                Metadata::opaque($input['parent_board_id']);
            }
            abort_unless($input['parent_item_id'] === null ? $input['parent_item_mapping_id'] === null && $input['parent_board_id'] === null : is_int($input['parent_item_mapping_id']) && $input['parent_item_mapping_id'] > 0, 422, 'Invalid generated document lineage.');
            foreach (['object_id', 'file_id'] as $key) {
                abort_unless(($input['entity_type'] === 'item-description') === ($input[$key] === null), 422, 'Invalid generated document identity.');
                if ($input[$key] !== null) {
                    Metadata::opaque($input[$key]);
                }
            }
        } elseif ($generatedHistory) {
            $reply = $input['entity_type'] === 'reply';
            abort_unless($input['history_mapping_id'] === null && $input['column_id'] === null && $input['source_index'] === null
                && $input['update_id'] !== null && $reply === ($input['reply_id'] !== null)
                && $input['source_id'] === ($reply ? $input['reply_id'] : $input['update_id'])
                && ($reply ? is_int($input['reply_to_document_mapping_id']) && $input['reply_to_document_mapping_id'] > 0 : $input['reply_to_document_mapping_id'] === null), 422, 'Invalid generated history association.');
        } else {
            abort_unless($history === ($input['history_mapping_id'] !== null) && $history === ($input['update_id'] !== null)
                && ($input['kind'] === 'reply') === ($input['reply_id'] !== null)
                && ($input['kind'] === 'file-column') === ($input['column_id'] !== null)
                && ($reference ? $input['source_index'] === null : ($history || $input['source_index'] !== null)), 422, 'Invalid document source association.');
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

        return new self($ordered);
    }
}
