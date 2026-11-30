<?php

namespace Tests\Unit;

use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\DocumentSource;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class BoardDiscussionOriginalsTest extends TestCase
{
    private $previousContainer;

    private $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        // Pure envelope tests: no environment, service providers, SQL, storage or source transport.
        $app = new Application(dirname(__DIR__, 2));
        $translator = new Translator(new ArrayLoader, 'en');
        $app->instance('translator', $translator);
        $app->instance('validator', new Factory($translator, $app));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function source(): array
    {
        return ['role' => 'fixture-discussion', 'entity_type' => 'board-post', 'source_id' => 'post-fictional', 'source_parent_id' => 'board-fictional',
            'source_board_mapping_id' => 12, 'kind' => 'generated-board-discussion', 'post_id' => 'post-fictional', 'reply_id' => null,
            'thread_mapping_id' => null, 'access_scope' => 'import-review', 'review_flags' => ['source_board_discussion_purpose_unresolved'],
            'discussion_revision' => 1, 'author' => ['source_id' => '-4', 'name' => 'Tamar Cohen'],
            'source_created_at' => null, 'source_updated_at' => '2020-02-29T09:30:52.123456789+02:00'];
    }

    private function payload(): array
    {
        return ['board_id' => 'board-fictional', 'post' => ['id' => 'post-fictional', 'item_id' => 'board-fictional',
            'body' => "  <p>Fictional Tamar Cohen\nשלום</p><script>Original text only</script>  ",
            'creator_id' => '-4', 'creator_name' => 'Tamar Cohen', 'created_at' => '2020-02-29', 'updated_at' => '2020-02-29T09:30:52.123456789+02:00',
            'assets' => [], 'replies' => [['id' => 'reply-fictional', 'parent_id' => 'post-fictional', 'body' => null,
                'creator_id' => null, 'creator_name' => null, 'created_at' => null, 'updated_at' => null, 'assets' => [['id' => 'image-fictional']]]]]];
    }

    public function test_preserves_original_strings_precision_order_and_genuine_reply_membership(): void
    {
        $source = DocumentSource::from($this->source());
        $payload = $this->payload();
        self::assertSame($payload, BoardDiscussionOriginals::validate($source, $payload));
        self::assertSame(['author' => $source->data['author'], 'source_created_at' => null,
            'source_updated_at' => $source->data['source_updated_at']], BoardDiscussionOriginals::attribution($payload['post']));
        self::assertTrue($source->isBoardDiscussion());
        self::assertSame(12, $source->contextMappingId());
        self::assertArrayNotHasKey('source_item_mapping_id', $source->data);
        self::assertTrue(BoardDiscussionOriginals::hasAsset($payload, 'post-fictional', 'reply-fictional', 'image-fictional'));
        self::assertFalse(BoardDiscussionOriginals::hasAsset($payload, 'post-fictional', null, 'image-fictional'));
        self::assertFalse(BoardDiscussionOriginals::hasAsset($payload, 'foreign-post', 'reply-fictional', 'image-fictional'));
        self::assertFalse(BoardDiscussionOriginals::hasAsset($payload, 'post-fictional', 'foreign-reply', 'image-fictional'));
    }

    public static function invalidOriginals(): array
    {
        return array_map(fn ($case) => [$case], ['wrong-board', 'foreign-item', 'wrong-root', 'wrong-parent', 'duplicate-reply',
            'root-as-reply', 'duplicate-asset', 'asset-extra-key', 'unexpected-body-key', 'invalid-body', 'oversize-body', 'too-many-replies', 'oversize-total']);
    }

    #[DataProvider('invalidOriginals')]
    public function test_refuses_malformed_foreign_duplicate_or_oversize_originals(string $case): void
    {
        $payload = $this->payload();
        switch ($case) {
            case 'wrong-board': $payload['board_id'] = 'foreign-board';
                break;
            case 'foreign-item': $payload['post']['item_id'] = 'real-item';
                break;
            case 'wrong-root': $payload['post']['id'] = 'foreign-post';
                break;
            case 'wrong-parent': $payload['post']['replies'][0]['parent_id'] = 'foreign-post';
                break;
            case 'duplicate-reply': $payload['post']['replies'][] = $payload['post']['replies'][0];
                break;
            case 'root-as-reply': $payload['post']['replies'][0]['id'] = $payload['post']['id'];
                break;
            case 'duplicate-asset': $payload['post']['replies'][0]['assets'][] = $payload['post']['replies'][0]['assets'][0];
                break;
            case 'asset-extra-key': $payload['post']['replies'][0]['assets'][0]['url'] = 'https://fictional.example.test/private';
                break;
            case 'unexpected-body-key': $payload['post']['rendered_body'] = '<b>Fake normalization</b>';
                break;
            case 'invalid-body': $payload['post']['body'] = "original\0body";
                break;
            case 'oversize-body': $payload['post']['body'] = str_repeat('a', 1048577);
                break;
            case 'too-many-replies': $payload['post']['replies'] = array_fill(0, 501, $payload['post']['replies'][0]);
                break;
            case 'oversize-total':
                $payload['post']['body'] = str_repeat('a', 1048576);
                $payload['post']['replies'][0]['body'] = str_repeat('b', 1048576);
                break;
        }
        $this->expectException(in_array($case, ['asset-extra-key', 'unexpected-body-key'], true) ? ValidationException::class : HttpException::class);
        BoardDiscussionOriginals::validate(DocumentSource::from($this->source()), $payload);
    }

    public static function invalidSource(): array
    {
        return array_map(fn ($case) => [$case], ['item-key', 'history-key', 'profile', 'missing-review', 'new-revision', 'foreign-post', 'reply-root', 'missing-thread']);
    }

    #[DataProvider('invalidSource')]
    public function test_refuses_item_substitution_and_access_scope_or_lineage_downgrades(string $case): void
    {
        $source = $this->source();
        switch ($case) {
            case 'item-key': $source['source_item_mapping_id'] = 12;
                break;
            case 'history-key': $source['history_mapping_id'] = 12;
                break;
            case 'profile': $source['access_scope'] = 'profile';
                break;
            case 'missing-review': $source['review_flags'] = [];
                break;
            case 'new-revision': $source['discussion_revision'] = 2;
                break;
            case 'foreign-post': $source['post_id'] = 'another-post';
                break;
            case 'reply-root': $source['reply_id'] = 'reply-fictional';
                break;
            case 'missing-thread':
                $source['kind'] = 'board-discussion-attachment';
                $source['entity_type'] = 'asset';
                $source['source_id'] = 'image-fictional';
                break;
        }
        try {
            DocumentSource::from($source);
        } catch (HttpException|ValidationException) {
            self::assertTrue(true);

            return;
        }
        self::fail('The invalid typed board source was accepted.');
    }
}
