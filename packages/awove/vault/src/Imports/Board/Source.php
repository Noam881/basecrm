<?php

namespace Awove\Vault\Imports\Board;

use App\Integrations\Monday\AssetDownloader;
use App\Integrations\Monday\AssetLocation;
use App\Integrations\Monday\ReadOnlyClient;
use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Vault\Files;
use Awove\Vault\Imports\ImportWindow;
use Awove\Vault\Imports\MondaySource;
use Awove\Vault\Imports\MondaySourceFailure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Exact genuine Board membership; bodies/URLs only inside the original real unlocked Request. */
class Source
{
    private const METADATA = 'query BaseCrmVaultBoardMetadata($boards:[ID!]!){me{account{id}} version{value} boards(ids:$boards,limit:1,state:all){id updates(board_updates_only:true,limit:100,page:1){id item_id creator_id created_at updated_at assets{id} replies{id creator_id created_at updated_at assets{id}}}}}';

    private const BODY = 'query BaseCrmVaultBoardOriginal($posts:[ID!]!){me{account{id}} version{value} updates(ids:$posts,limit:1,page:1){id item_id creator_id created_at updated_at assets{id} body replies{id creator_id created_at updated_at assets{id} body}}}';

    private const ASSET = 'query BaseCrmVaultBoardAsset($ids:[ID!]!){me{account{id}} version{value} assets(ids:$ids){id name file_extension file_size created_at public_url}}';

    public function __construct(private MondaySource $transport, private AssetDownloader $downloader) {}

    public function thread(Request $request, Plan $plan, array $thread, \Closure $authorize): array
    {
        $this->margin($request, 85);
        $this->scope($plan, $thread);
        $before = $this->metadata($request, $plan, $authorize);
        $one = $this->body($request, $plan, $thread, $authorize);
        $two = $this->body($request, $plan, $thread, $authorize);
        $after = $this->metadata($request, $plan, $authorize);
        MondaySourceFailure::check($before === $after && $one === $two, 'source_mismatch');
        $plan->assertCurrent();
        $authorize();

        return $two;
    }

    public function asset(Request $request, Plan $plan, array $thread, array $occurrence, \Closure $authorize): array
    {
        $this->margin($request, 85);
        $this->scope($plan, $thread);
        abort_unless(in_array(SourceActivityEnvelope::json($occurrence), array_map(fn ($a) => SourceActivityEnvelope::json($a), $thread['assets']), true), 403);
        $before = $this->metadata($request, $plan, $authorize);
        $data = $this->query($request, self::ASSET, ['ids' => [$occurrence['asset_id']]], $authorize);
        $this->account($data, $plan);
        MondaySourceFailure::check(is_array($data['assets'] ?? null) && array_is_list($data['assets']) && count($data['assets']) === 1, 'source_mismatch');
        $asset = $data['assets'][0];
        abort_unless(is_array($asset) && ($asset['id'] ?? null) === $occurrence['asset_id'] && is_string($asset['name'] ?? null)
            && is_string($asset['file_extension'] ?? null) && preg_match('/^\.?[A-Za-z0-9]{1,16}$/D', $asset['file_extension']) === 1
            && is_int($asset['file_size'] ?? null) && $asset['file_size'] > 0 && $asset['file_size'] <= Files::MAX_BYTES
            && array_key_exists('created_at', $asset) && ($asset['created_at'] === null || is_string($asset['created_at'])) && is_string($asset['public_url'] ?? null), 422);
        $extension = strtolower(ltrim($asset['file_extension'], '.'));
        abort_unless(in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) && Files::supports($extension)
            && strtolower(pathinfo($asset['name'], PATHINFO_EXTENSION)) === $extension, 422);
        $location = AssetLocation::fromSource($asset['id'], $asset['name'], $extension, $asset['file_size'], $asset['public_url']);
        $this->margin($request, 25);
        $authorize();
        $plain = $this->downloader->download($location, Files::MAX_BYTES);
        try {
            $authorize();
            $info = app(Files::class)->information($asset['name'], $plain);
            abort_unless($info['size_bytes'] === $location->size() && $info['extension'] === $extension
                && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true), 422);
            $after = $this->metadata($request, $plan, $authorize);
            MondaySourceFailure::check($before === $after, 'source_mismatch');
            $authorize();
            $source = ['provider' => 'monday', 'board_id' => $plan->data['board_id'], 'post_id' => $thread['metadata']['id'], 'reply_id' => $occurrence['reply_id'],
                'asset_id' => $asset['id'], 'source_index' => $occurrence['source_index'], 'original_name' => $asset['name'], 'file_extension' => $asset['file_extension'],
                'created_at' => $asset['created_at'], 'creator_id' => null, 'creator' => null];
            abort_unless(strlen(SourceActivityEnvelope::json($source)) <= 32768, 422);

            return ['plaintext' => $plain, 'source' => $source];
        } catch (\Throwable $error) {
            sodium_memzero($plain);
            throw $error;
        }
    }

    private function metadata(Request $request, Plan $plan, \Closure $authorize): array
    {
        $data = $this->query($request, self::METADATA, ['boards' => [$plan->data['board_id']]], $authorize);
        $this->account($data, $plan);
        MondaySourceFailure::check(is_array($data['boards'] ?? null) && count($data['boards']) === 1 && ($data['boards'][0]['id'] ?? null) === $plan->data['board_id']
            && is_array($data['boards'][0]['updates'] ?? null) && array_is_list($data['boards'][0]['updates']) && count($data['boards'][0]['updates']) === count($plan->data['threads']), 'source_mismatch');
        $result = [];
        $known = [];
        foreach ($plan->data['threads'] as $thread) {
            $known[$thread['metadata']['id']] = $thread['metadata'];
        }
        foreach ($data['boards'][0]['updates'] as $post) {
            try {
                $meta = Plan::metadata($post, $plan->data['board_id']);
            } catch (ValidationException|HttpExceptionInterface) {
                $authorize();
                MondaySourceFailure::check(false, 'source_mismatch');

                continue;
            }
            MondaySourceFailure::check(isset($known[$meta['id']]) && ! isset($result[$meta['id']]), 'source_mismatch');
            $expected = $known[$meta['id']];
            MondaySourceFailure::check(SourceActivityEnvelope::json(CatalogPolicy::metadata($meta)) === SourceActivityEnvelope::json(CatalogPolicy::metadata($expected)), 'source_mismatch');
            $result[$meta['id']] = CatalogPolicy::metadata($meta);
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    private function body(Request $request, Plan $plan, array $thread, \Closure $authorize): array
    {
        $data = $this->query($request, self::BODY, ['posts' => [$thread['metadata']['id']]], $authorize);
        $this->account($data, $plan);
        MondaySourceFailure::check(is_array($data['updates'] ?? null) && array_is_list($data['updates']) && count($data['updates']) === 1, 'source_mismatch');
        $post = $data['updates'][0];
        MondaySourceFailure::check(is_array($post) && is_array($post['replies'] ?? null), 'source_mismatch');
        Metadata::exact($post, ['id', 'item_id', 'creator_id', 'created_at', 'updated_at', 'assets', 'body', 'replies']);
        $post['creator_name'] = null; // No direct source author-name proof was requested; never substitute a current native user.
        foreach ($post['replies'] as &$reply) {
            Metadata::exact($reply, ['id', 'creator_id', 'created_at', 'updated_at', 'assets', 'body']);
            $reply['creator_name'] = null;
            $reply['parent_id'] = $post['id']; // Actual nested Reply→Update relationship, not an Item guess.
        }
        unset($reply);
        $original = BoardDiscussionOriginals::validate($plan->source($thread), ['board_id' => $plan->data['board_id'], 'post' => $post]);
        MondaySourceFailure::check(SourceActivityEnvelope::json(CatalogPolicy::metadata($post)) === SourceActivityEnvelope::json(CatalogPolicy::metadata($thread['metadata'])), 'source_mismatch');

        return $original;
    }

    private function account(#[\SensitiveParameter] array $data, Plan $plan): void
    {
        MondaySourceFailure::check(($data['me']['account']['id'] ?? null) === $plan->data['account_id'] && ($data['version']['value'] ?? null) === ReadOnlyClient::API_VERSION, 'source_mismatch');
    }

    private function query(Request $request, string $query, array $variables, \Closure $authorize): array
    {
        $authorize();
        $result = $this->transport->query($request, $query, $variables);
        $authorize();

        return $result;
    }

    private function scope(Plan $plan, array $thread): void
    {
        $plan->assertCurrent();
        abort_unless(is_string($thread['metadata']['id'] ?? null)
            && SourceActivityEnvelope::json($thread) === SourceActivityEnvelope::json($plan->thread($thread['metadata']['id'])), 403);
    }

    private function margin(Request $request, int $seconds): void
    {
        abort_unless(ImportWindow::require($request)->expiresAt->greaterThan(now()->addSeconds($seconds)), 423);
    }
}
