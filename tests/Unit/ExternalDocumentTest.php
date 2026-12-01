<?php

namespace Tests\Unit;

use Awove\Core\Imports\ExternalDocumentDownload;
use Awove\Core\Imports\ExternalDocumentFailed;
use Awove\Core\Imports\ExternalDocumentOriginal;
use Awove\Core\Imports\ExternalDocumentProvider;
use Awove\Core\Imports\ExternalDocumentProviders;
use Awove\Core\Imports\ExternalDocumentSource;
use Awove\Core\Imports\HttpsFileTransport;
use Illuminate\Container\Container;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ExternalDocumentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('encrypter', new Encrypter(str_repeat('F', 32), 'AES-256-CBC'));
        Container::setInstance($app);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    private function source(): array
    {
        return ['role' => 'transactional-links', 'kind' => 'external-document', 'board_id' => '9001', 'item_id' => '9002',
            'item_mapping_id' => 1, 'original_mapping_id' => 2, 'original_revision' => 1, 'column_id' => 'proposal_link', 'source_index' => 0,
            'remote_provider' => 'fixture-documents', 'provider_document_id' => null, 'link_digest' => null];
    }

    public function test_identity_uses_a_real_source_occurrence_without_target_or_asset_substitution(): void
    {
        $source = $this->source();
        $identity = ExternalDocumentSource::from($source)->identity();
        self::assertSame('external-document-occurrence', $identity['entity_type']);
        self::assertSame('9002', $identity['entity_id']);
        self::assertSame('external-document', $identity['target_role']);
        foreach (['role' => 'finance-links', 'item_mapping_id' => 8, 'original_mapping_id' => 9, 'original_revision' => 2,
            'provider_document_id' => 'actual-provider-id', 'remote_provider' => 'other-provider', 'link_digest' => str_repeat('a', 64)] as $key => $value) {
            self::assertSame($identity, ExternalDocumentSource::from([...$source, $key => $value])->identity());
        }
        self::assertNotSame($identity, ExternalDocumentSource::from([...$source, 'column_id' => 'another_link'])->identity());
    }

    public function test_forbidden_urls_unknown_fields_and_guessed_asset_identity_are_not_admitted_or_leaked(): void
    {
        foreach ([['url' => 'https://docs.example.test/secret?token=fictional-private-token'], ['asset_id' => 'invented'], ['source_index' => 1], ['original_revision' => 0]] as $extra) {
            try {
                ExternalDocumentSource::from([...$this->source(), ...$extra]);
                self::fail('Invalid occurrence accepted.');
            } catch (HttpException $error) {
                self::assertSame(422, $error->getStatusCode());
                self::assertStringNotContainsString('fictional-private-token', $error->__toString());
            }
        }
    }

    public function test_original_json_is_not_rewritten_and_capabilities_are_opaque(): void
    {
        $raw = ' {"url":"https://docs.example.test/download?token=fictional-private-token","text":"Fictional proposal","changed_at":null} ';
        $original = ExternalDocumentOriginal::fromJson($raw);
        self::assertSame('https://docs.example.test/download?token=fictional-private-token', $original->url());
        self::assertSame(hash_hmac('sha256', "external-link:v1\0".$raw, str_repeat('F', 32)), $original->digest());
        self::assertNotSame($original->digest(), ExternalDocumentOriginal::fromJson(trim($raw))->digest());
        self::assertStringNotContainsString('fictional-private-token', var_export($original, true));
        self::assertStringNotContainsString('fictional-private-token', json_encode($original));
        $this->expectException(\LogicException::class);
        serialize($original);
    }

    public function test_ambiguous_or_untyped_link_representations_remain_unimported(): void
    {
        foreach (['null', '[]', '{}', '{"url":"https://docs.example.test/a","url":"https://docs.example.test/b"}',
            '{"url":"https://docs.example.test/a","u\\u0072l":"https://docs.example.test/b"}',
            '{"url":"https://docs.example.test/a","unknown":"private"}', '{"url":{"nested":"private"}}',
            '{"url":"https://docs.example.test/a",}', '{"url":"https://docs.example.test/a\\n"}'] as $raw) {
            try {
                ExternalDocumentOriginal::fromJson($raw);
                self::fail('Ambiguous original accepted.');
            } catch (HttpException $error) {
                self::assertSame(422, $error->getStatusCode());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function test_provider_policies_are_absent_by_default_and_route_errors_have_no_original_or_previous(): void
    {
        $registry = new ExternalDocumentProviders(new HttpsFileTransport);
        $source = ExternalDocumentSource::from($this->source());
        try {
            $registry->authorize('fixture-source', $source);
            self::fail('Absent provider accepted.');
        } catch (HttpException $error) {
            self::assertSame(403, $error->getStatusCode());
        }
        $provider = new class implements ExternalDocumentProvider
        {
            public function hosts(): array
            {
                return ['docs.example.test'];
            }

            public function authorizeRoute(#[\SensitiveParameter] string $url): void
            {
                throw new \RuntimeException($url);
            }
        };
        $original = ExternalDocumentOriginal::fromJson('{"url":"https://docs.example.test/a?token=fictional-private-token"}');
        try {
            ExternalDocumentDownload::fetch($original, $provider, new HttpsFileTransport);
            self::fail('Throwing route accepted.');
        } catch (ExternalDocumentFailed $error) {
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('fictional-private-token', $error->__toString());
        }
    }
}
