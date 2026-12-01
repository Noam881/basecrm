<?php

namespace Tests\Unit;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Mapping;
use Awove\Finance\History\Files\ExternalSourcePolicy;
use Awove\Finance\History\Files\Source;
use Awove\Finance\History\Files\SourcePolicy;
use Awove\Finance\History\Files\Sources;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** No Application, providers, environment, SQL, files or transport. */
class FinanceExternalDocumentSourceTest extends TestCase
{
    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new FinanceExternalAbortContainer;
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $container));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private static function external(): array
    {
        return ['role' => 'fixture-finance-external', 'kind' => 'external-document', 'board_id' => '000board-fictional', 'item_id' => '000item-fictional',
            'item_mapping_id' => 11, 'original_mapping_id' => 12, 'original_revision' => 1, 'column_id' => 'link-fictional', 'source_index' => 0,
            'remote_provider' => 'fixture-documents', 'provider_document_id' => null, 'link_digest' => null];
    }

    public function test_external_shape_has_genuine_occurrence_and_no_monday_asset_or_url(): void
    {
        $source = Source::from(array_reverse(self::external(), true));
        self::assertSame(self::external(), $source->data);
        self::assertTrue($source->isExternal());
        self::assertSame(12, $source->entryMappingId());
        self::assertSame('external-document-occurrence', $source->external()->identity()['entity_type']);
        self::assertSame('000item-fictional', $source->external()->identity()['entity_id']);
        self::assertSame('external-document', $source->external()->identity()['target_role']);
        foreach (['asset_id', 'url', 'author', 'source_created_at', 'source_updated_at'] as $key) {
            self::assertArrayNotHasKey($key, $source->data);
        }
        $otherParent = Source::from([...self::external(), 'item_mapping_id' => 100, 'original_mapping_id' => 200,
            'original_revision' => 2, 'provider_document_id' => 'provider-doc-fictional', 'link_digest' => str_repeat('a', 64)]);
        self::assertSame($source->external()->identity(), $otherParent->external()->identity());
        self::assertNotSame($source->external()->identity(), Source::from([...self::external(), 'column_id' => 'other-link'])->external()->identity());
    }

    public function test_old_asset_shape_and_serialization_are_unchanged(): void
    {
        $input = ['role' => 'finance-history-files', 'board_id' => 'board-fictional', 'asset_id' => 'asset-fictional',
            'item_mapping_id' => 11, 'item_id' => 'item-fictional', 'entry_mapping_id' => 12, 'kind' => 'file-column',
            'column_id' => 'files', 'source_index' => 0, 'update_id' => null, 'reply_id' => null, 'author' => ['source_id' => null, 'name' => null],
            'source_created_at' => null, 'source_updated_at' => null];
        $source = Source::from($input);
        self::assertSame($input, $source->data);
        self::assertFalse($source->isExternal());
        self::assertSame(12, $source->entryMappingId());
        $this->expectException(HttpException::class);
        $source->external();
    }

    public static function invalidExternal(): iterable
    {
        $case = 0;
        foreach ([['asset_id', 'invented-asset'], ['url', 'https://fictional.invalid/?token=PRIVATE_SENTINEL'], ['author', ['name' => 'invented']],
            ['source_index', 1], ['source_index', '0'], ['original_revision', '1'], ['original_revision', 0], ['original_revision', 1000001],
            ['item_mapping_id', '11'], ['original_mapping_id', 0], ['column_id', 'has space'], ['provider_document_id', 42],
            ['link_digest', str_repeat('A', 64)], ['remote_provider', 'has space']] as [$key, $value]) {
            yield $key.' '.($case++) => [[...self::external(), $key => $value]];
        }
    }

    #[DataProvider('invalidExternal')]
    public function test_refuses_fake_asset_expansions_or_coerced_occurrences(array $input): void
    {
        try {
            Source::from($input);
        } catch (HttpException|ValidationException) {
            self::assertTrue(true);

            return;
        }
        self::fail('Invalid external source was accepted.');
    }

    public function test_external_registry_is_default_deny_and_separate_from_existing_provider_registration(): void
    {
        $registry = new Sources;
        $batch = new Batch(['provider' => 'fixture-origin']);
        $record = new Mapping(['target_role' => 'finance-history-record']);
        $entry = new Mapping(['target_role' => 'finance-history-entry']);
        $source = Source::from(self::external());
        $policy = new class implements ExternalSourcePolicy
        {
            public int $calls = 0;

            public function authorize($actor, Batch $batch, Mapping $recordMapping, Mapping $entryMapping, Source $source): void
            {
                abort_unless($source->data['provider_document_id'] === null && $source->data['column_id'] === 'link-fictional', 403);
                $this->calls++;
            }
        };
        $registry->register('fixture-origin', $policy);
        try {
            $registry->authorize(null, $batch, $record, $entry, $source);
            self::fail('Legacy registry authorized an external occurrence.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $registry->registerExternal('fixture-origin', 'fixture-finance-external', $policy);
        $registry->authorize(null, $batch, $record, $entry, $source);
        self::assertSame(1, $policy->calls);
        self::assertInstanceOf(SourcePolicy::class, $policy);
        $this->expectException(\LogicException::class);
        $registry->registerExternal('fixture-origin', 'fixture-finance-external', $policy);
    }
}

class FinanceExternalAbortContainer extends Container
{
    public function abort($code, $message = '', array $headers = []): never
    {
        throw new HttpException($code, $message, null, $headers);
    }
}
