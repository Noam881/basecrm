<?php

namespace Awove\Vault\Imports\Board;

use App\Integrations\Monday\ReadOnlyClient;
use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Installation;
use Awove\Vault\Imports\PrivateFile;

/** Deployment-owned metadata only. No source body, URL, filename or caller-selected destination. */
final readonly class Plan
{
    public const ROLE = 'monday-protected-board';

    private function __construct(public array $data, public string $hash) {}

    public static function configured(): bool
    {
        return is_string(config('vault.monday_board_plan_file')) && config('vault.monday_board_plan_file') !== ''
            && is_string(config('vault.monday_board_plan_sha256')) && preg_match('/^[a-f0-9]{64}$/D', config('vault.monday_board_plan_sha256')) === 1;
    }

    public static function load(): self
    {
        $hash = Metadata::digest(config('vault.monday_board_plan_sha256'));
        $bytes = PrivateFile::read('vault.monday_board_plan_file', 524288);
        abort_unless(hash_equals($hash, hash('sha256', $bytes)), 503);
        $d = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        Metadata::exact($d, ['version', 'approved', 'installation_id', 'boundary', 'provider', 'account_id', 'api_version', 'code_revision', 'mapping_revision', 'plan_revision',
            'batch_key', 'identity_mapping_id', 'board_mapping_id', 'company_id', 'board_id', 'threads']);
        abort_unless($d['version'] === 1 && $d['approved'] === true && $d['provider'] === 'monday' && $d['api_version'] === ReadOnlyClient::API_VERSION
            && $d['installation_id'] === Installation::manifest()['id'] && $d['boundary'] === Runtime::current()['boundary']
            && is_string($d['code_revision']) && preg_match('/^[a-f0-9]{40}$/D', $d['code_revision']) === 1
            && is_int($d['identity_mapping_id']) && $d['identity_mapping_id'] > 0 && is_int($d['board_mapping_id']) && $d['board_mapping_id'] > 0
            && is_int($d['company_id']) && $d['company_id'] > 0 && $d['identity_mapping_id'] !== $d['board_mapping_id'] && is_array($d['threads']) && array_is_list($d['threads'])
            && count($d['threads']) > 0 && count($d['threads']) <= 2, 503);
        foreach (['account_id', 'board_id'] as $k) {
            Metadata::opaque($d[$k]);
        }
        foreach (['mapping_revision', 'plan_revision'] as $k) {
            Metadata::digest($d[$k]);
        }
        Metadata::uuid($d['batch_key']);
        $seen = $keys = [];
        foreach ($d['threads'] as $thread) {
            Metadata::exact($thread, ['request_key', 'metadata', 'assets']);
            $key = Metadata::uuid($thread['request_key']);
            abort_unless(! isset($keys[$key]), 503);
            $keys[$key] = true;
            $meta = self::metadata($thread['metadata'], $d['board_id']);
            abort_unless(! isset($seen[$meta['id']]), 503);
            $seen[$meta['id']] = true;
            abort_unless(is_array($thread['assets']) && array_is_list($thread['assets']), 503);
            $expected = [];
            foreach ([['reply_id' => null, 'assets' => $meta['assets']], ...array_map(fn ($r) => ['reply_id' => $r['id'], 'assets' => $r['assets']], $meta['replies'])] as $entry) {
                foreach ($entry['assets'] as $index => $asset) {
                    $expected[] = ['asset_id' => $asset['id'], 'reply_id' => $entry['reply_id'], 'source_index' => $index];
                }
            }
            abort_unless(count($expected) === count($thread['assets']), 503);
            foreach ($thread['assets'] as $index => $asset) {
                Metadata::exact($asset, ['asset_id', 'reply_id', 'source_index', 'request_key']);
                abort_unless(array_intersect_key($asset, $expected[$index]) === $expected[$index], 503);
                $uuid = Metadata::uuid($asset['request_key']);
                abort_unless(! isset($keys[$uuid]), 503);
                $keys[$uuid] = true;
            }
        }

        return new self($d, $hash);
    }

    public static function metadata(array $m, string $board): array
    {
        Metadata::exact($m, ['id', 'item_id', 'creator_id', 'created_at', 'updated_at', 'assets', 'replies']);
        Metadata::opaque($m['id']);
        abort_unless($m['item_id'] === null || $m['item_id'] === $board, 503);
        self::attributes($m);
        self::assetIds($m['assets']);
        abort_unless(is_array($m['replies']) && array_is_list($m['replies']) && count($m['replies']) <= 500, 503);
        $ids = [$m['id'] => true];
        foreach ($m['replies'] as $reply) {
            Metadata::exact($reply, ['id', 'creator_id', 'created_at', 'updated_at', 'assets']);
            Metadata::opaque($reply['id']);
            abort_unless(! isset($ids[$reply['id']]), 503);
            $ids[$reply['id']] = true;
            self::attributes($reply);
            self::assetIds($reply['assets']);
        }

        return $m;
    }

    public function thread(string $postId): array
    {
        $entries = array_values(array_filter($this->data['threads'], fn ($t) => $t['metadata']['id'] === $postId));
        abort_unless(count($entries) === 1, 403);

        return $entries[0];
    }

    public function source(array $thread): DocumentSource
    {
        $m = $thread['metadata'];
        $attribution = BoardDiscussionOriginals::attribution([...$m, 'creator_name' => null]);

        return DocumentSource::from(['role' => self::ROLE, 'entity_type' => 'board-post', 'source_id' => $m['id'], 'source_parent_id' => $this->data['board_id'],
            'source_board_mapping_id' => $this->data['board_mapping_id'], 'kind' => 'generated-board-discussion', 'post_id' => $m['id'], 'reply_id' => null,
            'thread_mapping_id' => null, 'access_scope' => 'import-review', 'review_flags' => ['source_board_discussion_purpose_unresolved', 'migration_pending_review', 'whole_owner_unclassified'],
            'discussion_revision' => 1, 'discussion_digest' => null, ...$attribution]);
    }

    public function assertCurrent(): void
    {
        abort_unless(hash_equals($this->hash, self::load()->hash), 409);
    }

    public static function occurrence(string $board, string $post, array $asset): string
    {
        return hash('sha256', SourceActivityEnvelope::json([$board, $post, $asset['reply_id'], $asset['source_index'], $asset['asset_id']]));
    }

    private static function attributes(array $entry): void
    {
        if ($entry['creator_id'] !== null) {
            Metadata::opaque($entry['creator_id']);
        }
        foreach (['created_at', 'updated_at'] as $k) {
            abort_unless($entry[$k] === null || is_string($entry[$k]) && strlen($entry[$k]) <= 128 && mb_check_encoding($entry[$k], 'UTF-8') && ! str_contains($entry[$k], "\0"), 503);
        }
    }

    private static function assetIds(mixed $assets): void
    {
        abort_unless(is_array($assets) && array_is_list($assets) && count($assets) <= 100, 503);
        $seen = [];
        foreach ($assets as $asset) {
            Metadata::exact($asset, ['id']);
            Metadata::opaque($asset['id']);
            abort_unless(! isset($seen[$asset['id']]), 503);
            $seen[$asset['id']] = true;
        }
    }
}
