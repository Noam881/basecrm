<?php

namespace Tests\Unit;

use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\DocumentSourcePolicy;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\SourceActivityEvidence;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivitySource;
use Awove\Core\Imports\SourceActivitySourcePolicy;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SourceActivitySourceTest extends TestCase
{
    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        // Only the native abort contract: no Application, providers, environment, SQL or source transport.
        Container::setInstance(new SourceActivityAbortContainer);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private static function metadata(): array
    {
        return ['id' => '000event-fixture', 'event' => 'Future_Code-1', 'entity' => 'FutureThing',
            'user_id' => '-4', 'created_at' => '20260102030405006', 'account_id' => 'account-fixture'];
    }

    private static function evidence(): array
    {
        return ['provider_matches' => [['board_id' => '000board-fixture', 'item_id' => '000item-fixture', 'mapping_id' => 17,
            'evidence' => [['report_sha256' => str_repeat('a', 64), 'selector_index' => 3, 'page' => 2]]]],
            'interpreted_references' => [['board_id' => 'board-reference', 'entity_type' => 'item', 'source_id' => 'item-reference',
                'mapping_id' => null, 'state' => 'unresolved']]];
    }

    private static function source(): array
    {
        return ['role' => 'fixture-activity', 'entity_type' => 'activity-event', 'source_id' => '000event-fixture',
            'source_parent_id' => '000board-fixture', 'source_board_mapping_id' => 11, 'kind' => 'generated-source-activity',
            'access_scope' => 'import-review', 'review_flags' => ['Fixture_00', 'source_activity_review_required'],
            'activity_revision' => 1, 'activity_digest' => null, 'metadata' => self::metadata(), 'evidence' => self::evidence()];
    }

    private static function changed(array $input, array $path, mixed $value): array
    {
        $slot = &$input;
        foreach ($path as $key) {
            $slot = &$slot[$key];
        }
        $slot = $value;

        return $input;
    }

    public function test_canonical_source_preserves_metadata_identifiers_flags_and_board_provenance(): void
    {
        $expected = self::source();
        $input = array_reverse($expected, true);
        $input['metadata'] = array_reverse($input['metadata'], true);
        unset($input['activity_digest']);
        self::assertSame($expected, SourceActivitySource::validate($input));
        $expected['activity_digest'] = str_repeat('f', 64);
        self::assertSame($expected, SourceActivitySource::validate($expected));
        self::assertNotSame($expected['source_id'], $expected['source_parent_id']);
        self::assertSame('-4', $expected['metadata']['user_id']);
    }

    public function test_evidence_keeps_provider_observations_separate_from_interpretation_and_preserves_order(): void
    {
        $expected = self::evidence();
        $expected['provider_matches'][0]['evidence'][] = ['report_sha256' => str_repeat('b', 64), 'selector_index' => 8, 'page' => 1];
        $expected['provider_matches'][] = ['board_id' => 'other-board', 'item_id' => 'other-item', 'mapping_id' => null,
            'evidence' => [['report_sha256' => str_repeat('a', 64), 'selector_index' => 4, 'page' => 2]]];
        $expected['interpreted_references'][] = ['board_id' => 'board-reference', 'entity_type' => 'board',
            'source_id' => 'board-reference', 'mapping_id' => 7, 'state' => 'verified'];
        $input = array_reverse($expected, true);
        $input['provider_matches'] = array_map(fn ($row) => array_reverse($row, true), $input['provider_matches']);
        $input['interpreted_references'] = array_map(fn ($row) => array_reverse($row, true), $input['interpreted_references']);
        self::assertSame($expected, SourceActivityEvidence::validate($input));
        self::assertSame([7, 17], SourceActivityEvidence::mappingIds($input));
        self::assertSame(['provider_matches' => [], 'interpreted_references' => []],
            SourceActivityEvidence::validate(['interpreted_references' => [], 'provider_matches' => []]));
    }

    public function test_all_mapping_ids_are_deduplicated_sorted_and_never_rounded(): void
    {
        $evidence = self::evidence();
        $evidence['provider_matches'][0]['mapping_id'] = PHP_INT_MAX;
        $evidence['interpreted_references'][0]['mapping_id'] = PHP_INT_MAX - 1;
        $evidence['interpreted_references'][0]['state'] = 'verified';
        $evidence['interpreted_references'][] = ['board_id' => 'another-board', 'entity_type' => 'board', 'source_id' => 'another-board',
            'mapping_id' => PHP_INT_MAX, 'state' => 'verified'];
        self::assertSame([PHP_INT_MAX - 1, PHP_INT_MAX], SourceActivityEvidence::mappingIds($evidence));
        self::assertSame([], SourceActivityEvidence::mappingIds(['provider_matches' => [], 'interpreted_references' => []]));
    }

    public function test_outputs_do_not_retain_mutable_input_references(): void
    {
        $id = '000item-fixture';
        $input = self::source();
        $input['evidence']['provider_matches'][0]['item_id'] = &$id;
        $out = SourceActivitySource::validate($input);
        $id = 'changed-after-validation';
        $input['metadata']['id'] = 'changed-event';
        $input['review_flags'][0] = 'changed-flag';
        self::assertSame(self::source(), $out);
    }

    public static function invalidSources(): iterable
    {
        $cases = [
            'extra raw data' => [[], 'data', 'RAW_FICTIONAL_SENTINEL'],
            'old item selector' => [[], 'source_item_mapping_id', 4],
            'old author attribution' => [[], 'author', ['source_id' => '-4']],
            'old backdating' => [[], 'source_created_at', '2001-01-01'],
            'wrong entity' => [[], 'entity_type', 'item'],
            'wrong kind' => [[], 'kind', 'generated-history'],
            'wrong access' => [[], 'access_scope', 'ordinary'],
            'role coercion' => [[], 'role', 12],
            'role uppercase' => [[], 'role', 'Fixture'],
            'role whitespace' => [[], 'role', ' fixture'],
            'role long' => [[], 'role', str_repeat('a', 65)],
            'event integer' => [[], 'source_id', 12],
            'board integer' => [[], 'source_parent_id', 12],
            'board URL' => [[], 'source_parent_id', 'https://fictional.invalid'],
            'board map string' => [[], 'source_board_mapping_id', '11'],
            'board map bool' => [[], 'source_board_mapping_id', true],
            'board map float' => [[], 'source_board_mapping_id', 11.0],
            'board map zero' => [[], 'source_board_mapping_id', 0],
            'board map negative' => [[], 'source_board_mapping_id', -1],
            'revision string' => [[], 'activity_revision', '1'],
            'revision bool' => [[], 'activity_revision', true],
            'revision future' => [[], 'activity_revision', 2],
            'missing protected flag' => [[], 'review_flags', ['other']],
            'duplicate flag' => [[], 'review_flags', ['source_activity_review_required', 'source_activity_review_required']],
            'flag coercion' => [[], 'review_flags', ['source_activity_review_required', 12]],
            'flag too long' => [[], 'review_flags', ['source_activity_review_required', str_repeat('a', 65)]],
            'flags object shape' => [[], 'review_flags', ['named' => 'source_activity_review_required']],
            'too many flags' => [[], 'review_flags', ['source_activity_review_required', ...array_map(fn ($n) => 'flag-'.$n, range(1, 20))]],
            'digest upper' => [[], 'activity_digest', str_repeat('A', 64)],
            'digest short' => [[], 'activity_digest', str_repeat('a', 63)],
            'digest coercion' => [[], 'activity_digest', 123],
            'metadata shape' => [[], 'metadata', null],
            'event differs' => [['metadata'], 'id', 'other-event'],
            'metadata ticks integer' => [['metadata'], 'created_at', 20260102030405006],
            'metadata ticks precision' => [['metadata'], 'created_at', '202601020304050060'],
            'metadata data expansion' => [['metadata'], 'data', 'RAW_FICTIONAL_SENTINEL'],
            'evidence shape' => [[], 'evidence', null],
        ];
        foreach ($cases as $name => [$path, $key, $value]) {
            yield $name => [self::changed(self::source(), [...$path, $key], $value)];
        }
        foreach (array_diff(array_keys(self::source()), ['activity_digest']) as $key) {
            $input = self::source();
            unset($input[$key]);
            yield 'missing '.$key => [$input];
        }
    }

    #[DataProvider('invalidSources')]
    public function test_source_refuses_shape_coercion_unprotected_scope_or_item_attribution(array $input): void
    {
        $this->assertInvalid(fn () => SourceActivitySource::validate($input), 'Invalid source activity source.');
    }

    public static function invalidEvidence(): iterable
    {
        $p = ['provider_matches', 0];
        $proof = [...$p, 'evidence', 0];
        $r = ['interpreted_references', 0];
        $cases = [
            'extra body' => [[], 'data', 'RAW_FICTIONAL_SENTINEL'],
            'provider nonlist' => [[], 'provider_matches', ['named' => self::evidence()['provider_matches'][0]]],
            'references nonlist' => [[], 'interpreted_references', ['named' => self::evidence()['interpreted_references'][0]]],
            'provider scalar' => [[], 'provider_matches', ['not-array']],
            'reference scalar' => [[], 'interpreted_references', ['not-array']],
            'provider extra URL' => [$p, 'url', 'https://fictional.invalid'],
            'provider board whitespace' => [$p, 'board_id', 'board fixture'],
            'provider item coercion' => [$p, 'item_id', 42],
            'provider item Unicode' => [$p, 'item_id', 'fictional-א'],
            'provider item too long' => [$p, 'item_id', str_repeat('x', 256)],
            'provider map zero' => [$p, 'mapping_id', 0],
            'provider map negative' => [$p, 'mapping_id', -2],
            'provider map bool' => [$p, 'mapping_id', true],
            'provider map string' => [$p, 'mapping_id', '17'],
            'provider map float' => [$p, 'mapping_id', 17.0],
            'proof empty' => [$p, 'evidence', []],
            'proof nonlist' => [$p, 'evidence', ['named' => self::evidence()['provider_matches'][0]['evidence'][0]]],
            'proof scalar' => [$p, 'evidence', ['not-array']],
            'proof extra key' => [$proof, 'raw', 'RAW_FICTIONAL_SENTINEL'],
            'proof digest upper' => [$proof, 'report_sha256', str_repeat('A', 64)],
            'proof digest length' => [$proof, 'report_sha256', str_repeat('a', 65)],
            'proof digest coercion' => [$proof, 'report_sha256', 123],
            'selector negative' => [$proof, 'selector_index', -1],
            'selector large' => [$proof, 'selector_index', 1000001],
            'selector string' => [$proof, 'selector_index', '3'],
            'selector bool' => [$proof, 'selector_index', true],
            'page zero' => [$proof, 'page', 0],
            'page large' => [$proof, 'page', 1000001],
            'page string' => [$proof, 'page', '2'],
            'page bool' => [$proof, 'page', true],
            'reference extra raw' => [$r, 'data', 'RAW_FICTIONAL_SENTINEL'],
            'reference board coercion' => [$r, 'board_id', 10],
            'reference source empty' => [$r, 'source_id', ''],
            'reference wrong entity' => [$r, 'entity_type', 'activity-event'],
            'reference wrong state' => [$r, 'state', 'resolved'],
            'verified without map' => [$r, 'state', 'verified'],
            'unresolved with map' => [$r, 'mapping_id', 9],
            'reference map bool' => [$r, 'mapping_id', false],
        ];
        foreach ($cases as $name => [$path, $key, $value]) {
            yield $name => [self::changed(self::evidence(), [...$path, $key], $value)];
        }
        foreach ([[], $p, $proof, $r] as $path) {
            $value = self::evidence();
            foreach ($path as $key) {
                $value = $value[$key];
            }
            foreach (array_keys($value) as $key) {
                $input = self::evidence();
                $slot = &$input;
                foreach ($path as $part) {
                    $slot = &$slot[$part];
                }
                unset($slot[$key]);
                unset($slot);
                yield 'missing '.implode('.', [...$path, $key]) => [$input];
            }
        }
        $e = self::evidence();
        $e['provider_matches'][] = [...$e['provider_matches'][0], 'mapping_id' => null];
        yield 'duplicate provider with different mapping' => [$e];
        $e = self::evidence();
        $e['provider_matches'][0]['evidence'][] = $e['provider_matches'][0]['evidence'][0];
        yield 'duplicate proof within member' => [$e];
        $e = self::evidence();
        $e['provider_matches'][] = [...$e['provider_matches'][0], 'item_id' => 'other-item'];
        yield 'same selector proof assigned to different member' => [$e];
        $e = self::evidence();
        $e['interpreted_references'][] = [...$e['interpreted_references'][0], 'mapping_id' => 4, 'state' => 'verified'];
        yield 'duplicate reference with changed interpretation' => [$e];
        yield 'provider count bound' => [self::changed(self::evidence(), ['provider_matches'], array_fill(0, 1582, []))];
        yield 'reference count bound' => [self::changed(self::evidence(), ['interpreted_references'], array_fill(0, 1582, []))];
        yield 'proof count bound' => [self::changed(self::evidence(), [...$p, 'evidence'], array_fill(0, 101, []))];
    }

    #[DataProvider('invalidEvidence')]
    public function test_evidence_refuses_invented_shapes_coercions_duplicate_facts_and_unverified_mappings(array $input): void
    {
        $this->assertInvalid(fn () => SourceActivityEvidence::validate($input), 'Invalid source activity evidence.');
        $this->assertInvalid(fn () => SourceActivityEvidence::mappingIds($input), 'Invalid source activity evidence.');
    }

    public function test_proof_boundaries_and_negative_or_leading_zero_opaque_ids_are_exact(): void
    {
        $evidence = self::evidence();
        $evidence['provider_matches'][0]['board_id'] = '-4';
        $evidence['provider_matches'][0]['item_id'] = str_repeat('0', 255);
        $evidence['provider_matches'][0]['evidence'] = [
            ['report_sha256' => str_repeat('0', 64), 'selector_index' => 0, 'page' => 1],
            ['report_sha256' => str_repeat('0', 64), 'selector_index' => 1000000, 'page' => 1000000],
        ];
        self::assertSame($evidence, SourceActivityEvidence::validate($evidence));
    }

    public function test_evidence_bounds_the_entire_canonical_json_not_just_individual_lists(): void
    {
        $evidence = ['provider_matches' => [], 'interpreted_references' => []];
        for ($i = 0; $i < 700; $i++) {
            $proofs = [];
            for ($page = 1; $page <= 10; $page++) {
                $proofs[] = ['report_sha256' => str_repeat('a', 64), 'selector_index' => $i, 'page' => $page];
            }
            $evidence['provider_matches'][] = ['board_id' => str_repeat('b', 255), 'item_id' => str_pad((string) $i, 255, 'x'),
                'mapping_id' => null, 'evidence' => $proofs];
        }
        $small = [...$evidence, 'provider_matches' => array_slice($evidence['provider_matches'], 0, 300)];
        self::assertLessThan(SourceActivityEvidence::MAX_BYTES, strlen(json_encode($small, JSON_THROW_ON_ERROR)));
        self::assertSame($small, SourceActivityEvidence::validate($small));
        self::assertGreaterThan(SourceActivityEvidence::MAX_BYTES, strlen(json_encode($evidence, JSON_THROW_ON_ERROR)));
        $this->assertInvalid(fn () => SourceActivityEvidence::validate($evidence), 'Invalid source activity evidence.');
    }

    public function test_policy_requires_the_raw_original_and_both_genuine_identity_and_board_context(): void
    {
        self::assertTrue((new ReflectionClass(SourceActivitySourcePolicy::class))->isInterface());
        self::assertTrue(is_subclass_of(SourceActivitySourcePolicy::class, DocumentSourcePolicy::class));
        $method = new ReflectionMethod(SourceActivitySourcePolicy::class, 'authorizeActivity');
        self::assertSame('void', (string) $method->getReturnType());
        self::assertSame([null, Batch::class, Mapping::class, Mapping::class, DocumentSource::class, SourceActivityOriginals::class],
            array_map(fn ($p) => $p->getType()?->__toString(), $method->getParameters()));
        self::assertCount(1, $method->getParameters()[5]->getAttributes(SensitiveParameter::class));
        foreach ([[SourceActivitySource::class, 'validate'], [SourceActivityEvidence::class, 'validate'], [SourceActivityEvidence::class, 'mappingIds']] as [$class, $name]) {
            self::assertCount(1, (new ReflectionMethod($class, $name))->getParameters()[0]->getAttributes(SensitiveParameter::class));
        }
    }

    private function assertInvalid(callable $run, string $message): void
    {
        try {
            $run();
            self::fail('Invalid activity metadata was accepted.');
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertSame($message, $e->getMessage());
            // PHPUnit itself retains all data sets; inspect the owned contract frames only.
            $frames = array_filter($e->getTrace(), fn ($frame) => str_starts_with($frame['class'] ?? '', 'Awove\\Core\\Imports\\'));
            self::assertStringNotContainsString('RAW_FICTIONAL_SENTINEL', print_r($frames, true));
            self::assertStringNotContainsString('https://fictional.invalid', print_r($frames, true));
        }
    }
}

/** Abort-only pure fixture. It deliberately has no application/provider/database bindings. */
class SourceActivityAbortContainer extends Container
{
    public function abort($code, $message = '', array $headers = []): never
    {
        throw new HttpException($code, $message, null, $headers);
    }
}
