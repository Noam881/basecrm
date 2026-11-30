<?php

namespace Awove\Core\Imports;

/** Exact bounded thread originals, never rendered as HTML or confused with Item updates. */
final class BoardDiscussionOriginals
{
    public const HEADER = "Generated board discussion export — created by Base CRM, not an uploaded asset or Item activity.\n\n";

    public static function validate(DocumentSource $source, #[\SensitiveParameter] array $payload): array
    {
        Metadata::exact($payload, ['board_id', 'post']);
        abort_unless($source->data['kind'] === 'generated-board-discussion' && $payload['board_id'] === $source->data['source_parent_id']
            && is_array($payload['post']), 422, 'Original board discussion changed.');
        $post = $payload['post'];
        Metadata::exact($post, ['id', 'item_id', 'body', 'creator_id', 'creator_name', 'created_at', 'updated_at', 'assets', 'replies']);
        abort_unless($post['id'] === $source->data['post_id'] && ($post['item_id'] === null || $post['item_id'] === $payload['board_id'])
            && is_array($post['replies']) && array_is_list($post['replies']) && count($post['replies']) <= 500, 422, 'Original board discussion lineage changed.');
        self::entry($post);
        $seen = [$post['id'] => true];
        foreach ($post['replies'] as $reply) {
            abort_unless(is_array($reply), 422, 'Invalid original board reply.');
            Metadata::exact($reply, ['id', 'parent_id', 'body', 'creator_id', 'creator_name', 'created_at', 'updated_at', 'assets']);
            $id = Metadata::opaque($reply['id']);
            abort_unless(! isset($seen[$id]) && $reply['parent_id'] === $post['id'], 422, 'Original board reply parent changed.');
            $seen[$id] = true;
            self::entry($reply);
        }
        abort_unless(strlen(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) <= 2097152,
            422, 'Original board discussion is too large.');

        return $payload;
    }

    /** Date-only/raw date precision stays inside the original; no midnight or parent-author substitution. */
    public static function attribution(#[\SensitiveParameter] array $entry): array
    {
        return DocumentOriginals::attribution(['document_metadata' => [
            'created_by' => $entry['creator_id'] === null ? null : ['id' => $entry['creator_id'], 'name' => $entry['creator_name']],
            'created_at' => $entry['created_at'], 'updated_at' => $entry['updated_at'],
        ]]);
    }

    public static function hasAsset(#[\SensitiveParameter] array $payload, string $postId, ?string $replyId, string $assetId): bool
    {
        if ($payload['post']['id'] !== $postId) {
            return false;
        }
        $entry = $payload['post'];
        if ($replyId !== null) {
            $replies = array_values(array_filter($entry['replies'], fn ($reply) => $reply['id'] === $replyId && $reply['parent_id'] === $postId));
            if (count($replies) !== 1) {
                return false;
            }
            $entry = $replies[0];
        }

        return in_array($assetId, array_column($entry['assets'], 'id'), true);
    }

    private static function entry(#[\SensitiveParameter] array $entry): void
    {
        Metadata::opaque($entry['id']);
        if ($entry['creator_id'] !== null) {
            Metadata::opaque($entry['creator_id']);
        }
        foreach (['creator_name' => 16384, 'created_at' => 128, 'updated_at' => 128, 'body' => 1048576] as $key => $maximum) {
            $value = $entry[$key];
            abort_unless($value === null || is_string($value) && strlen($value) <= $maximum && mb_check_encoding($value, 'UTF-8')
                && ! str_contains($value, "\0"), 422, 'Invalid original board discussion text.');
        }
        abort_unless(is_array($entry['assets']) && array_is_list($entry['assets']) && count($entry['assets']) <= 100, 422, 'Invalid original board assets.');
        $seen = [];
        foreach ($entry['assets'] as $asset) {
            abort_unless(is_array($asset), 422, 'Invalid original board asset.');
            Metadata::exact($asset, ['id']);
            $id = Metadata::opaque($asset['id']);
            abort_unless(! isset($seen[$id]), 422, 'Duplicate original board asset.');
            $seen[$id] = true;
        }
        // Validate bounded source attribution; original strings remain untouched above.
        self::attribution($entry);
    }
}
