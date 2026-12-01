<?php

namespace Tests\Unit;

use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivityReviewContext;
use Illuminate\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class SourceActivityEnvelopeTest extends TestCase
{
    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        // Abort-only fixture, with no Application, providers, environment, SQL or transport bindings.
        Container::setInstance(new SourceActivityEnvelopeAbortContainer);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private static function metadata(): array
    {
        return ['id' => '000event-envelope-fixture', 'event' => 'Future_Code-1', 'entity' => 'FutureEntity',
            'user_id' => '-4', 'created_at' => '20260102030405006', 'account_id' => 'account-envelope-fixture'];
    }

    private static function envelope(string $data = 'fictional raw scalar'): array
    {
        return ['schema' => 1, 'metadata' => self::metadata(), 'data_encoding' => 'base64', 'data' => base64_encode($data)];
    }

    private static function context(): array
    {
        return ['role' => 'fixture-review', 'revision' => 1, 'whole_owner' => 'unknown',
            'review_flags' => ['Fixture_00', 'source_activity_review_required'], 'metadata' => self::metadata(),
            'evidence' => ['provider_matches' => [['board_id' => '000board-fixture', 'item_id' => '000item-fixture', 'mapping_id' => null,
                'evidence' => [['report_sha256' => str_repeat('a', 64), 'selector_index' => 0, 'page' => 1]]]],
                'interpreted_references' => [['board_id' => 'other-board', 'entity_type' => 'board', 'source_id' => 'other-board',
                    'mapping_id' => 12, 'state' => 'verified']]]];
    }

    public static function exactScalars(): iterable
    {
        yield 'empty String' => [''];
        yield 'only whitespace' => [" \t\r\n "];
        yield 'non JSON' => ['this is deliberately not JSON'];
        yield 'NUL and controls' => ["\0before\x01middle\x1Fafter\0"];
        yield 'literal escapes' => ['{"literal":"\\u0000\\n\\\\","quote":"\\\""}'];
        yield 'large lexemes' => ['{"n":1234567890123456789012345678901234567890,"d":0.00000000000000000000000000100}'];
        yield 'unicode and direction marks' => ["שלום \u{200F}עברית\u{200E} 🧪 \u{FEFF}"];
        yield 'combining sequence' => ["e\u{0301} / é"];
        yield 'apparent null JSON' => ['null'];
        yield 'HTML remains opaque' => ['<script>fictional()</script>'];
    }

    #[DataProvider('exactScalars')]
    public function test_exact_string_survives_base64_storage_and_json_reordering_without_interpretation(string $data): void
    {
        $original = SourceActivityOriginals::from(['metadata' => self::metadata(), 'data' => $data]);
        $envelope = SourceActivityEnvelope::encode($original);
        self::assertSame(self::envelope($data), $envelope);
        self::assertSame(base64_encode($data), $envelope['data']);
        $stored = json_decode(SourceActivityEnvelope::json($envelope), true, 64, JSON_THROW_ON_ERROR);
        $decoded = SourceActivityEnvelope::decode($stored);
        self::assertSame(['metadata' => self::metadata(), 'data' => $data], $decoded->original());
        self::assertSame($data, $original->data());
        self::assertSame(self::envelope($data), SourceActivityEnvelope::encode($decoded));
        self::assertStringNotContainsString('\\u0000', SourceActivityEnvelope::json($envelope));
    }

    public function test_maximum_decoded_budget_is_exact_even_when_base64_lengths_do_not_change(): void
    {
        $data = str_repeat("\0", SourceActivityOriginals::MAX_DATA_BYTES);
        $maximum = SourceActivityEnvelope::encode(SourceActivityOriginals::from(['metadata' => self::metadata(), 'data' => $data]));
        self::assertSame($data, SourceActivityEnvelope::decode($maximum)->data());
        $oneByteOver = self::envelope($data."\0");
        self::assertSame(strlen($maximum['data']), strlen($oneByteOver['data']), 'Encoded length alone must not accept decoded overflow.');
        $this->assertRefused(fn () => SourceActivityEnvelope::decode($oneByteOver));
        $this->assertRefused(fn () => SourceActivityEnvelope::decode(self::envelope($data.str_repeat("\0", 3))));
    }

    public static function invalidEnvelopes(): iterable
    {
        foreach (array_keys(self::envelope()) as $key) {
            $input = self::envelope();
            unset($input[$key]);
            yield 'missing '.$key => [$input];
        }
        foreach ([
            'schema string' => ['schema', '1'], 'schema bool' => ['schema', true], 'schema float' => ['schema', 1.0],
            'schema future' => ['schema', 2], 'encoding upper' => ['data_encoding', 'BASE64'], 'encoding plain' => ['data_encoding', 'plain'],
            'data integer' => ['data', 10], 'data null' => ['data', null], 'data bool' => ['data', false], 'data array' => ['data', []],
            'non canonical pad bits one' => ['data', 'Zh=='], 'non canonical pad bits two' => ['data', 'Zm9='],
            'missing padding' => ['data', 'Zg'], 'extra padding' => ['data', 'Zg==='], 'embedded newline' => ['data', "Zg==\n"],
            'embedded whitespace' => ['data', ' Zg=='], 'URL alphabet' => ['data', '_w=='], 'invalid alphabet' => ['data', '!@#$'],
            'impossible quantum' => ['data', 'A'], 'invalid decoded UTF8' => ['data', '/w=='],
            'metadata null' => ['metadata', null], 'metadata scalar' => ['metadata', 'FICTIONAL_RAW_SENTINEL'],
            'raw expansion' => ['raw', 'FICTIONAL_RAW_SENTINEL'], 'URL expansion' => ['url', 'https://fictional.invalid'],
        ] as $name => [$key, $value]) {
            yield $name => [[...self::envelope(), $key => $value]];
        }
        foreach ([
            'id' => 12, 'event' => 'event has spaces', 'entity' => '1wrong', 'user_id' => null,
            'created_at' => 20260102030405006, 'account_id' => 'account/fixture', 'data' => 'FICTIONAL_RAW_SENTINEL',
        ] as $key => $value) {
            yield 'bad metadata '.$key => [[...self::envelope(), 'metadata' => [...self::metadata(), $key => $value]]];
        }
        foreach (array_keys(self::metadata()) as $key) {
            $metadata = self::metadata();
            unset($metadata[$key]);
            yield 'missing metadata '.$key => [[...self::envelope(), 'metadata' => $metadata]];
        }
    }

    #[DataProvider('invalidEnvelopes')]
    public function test_decode_refuses_malformed_noncanonical_or_unbounded_envelopes_with_safe_errors(array $input): void
    {
        $this->assertRefused(fn () => SourceActivityEnvelope::decode($input));
    }

    public function test_json_canonicalizes_nested_object_order_but_preserves_list_and_scalar_meaning(): void
    {
        $data = '{"z":1,"a":2}';
        $a = ['envelope' => self::envelope($data), 'evidence' => [
            ['page' => 2, 'report' => ['z' => 'last', 'a' => 'first']],
            ['page' => 1, 'report' => ['x' => 'another']],
        ]];
        $b = ['evidence' => [
            ['report' => ['a' => 'first', 'z' => 'last'], 'page' => 2],
            ['report' => ['x' => 'another'], 'page' => 1],
        ], 'envelope' => array_reverse(self::envelope($data), true)];
        $b['envelope']['metadata'] = array_reverse(self::metadata(), true);
        self::assertSame(SourceActivityEnvelope::json($a), SourceActivityEnvelope::json($b));
        $b['evidence'] = array_reverse($b['evidence']);
        self::assertNotSame(SourceActivityEnvelope::json($a), SourceActivityEnvelope::json($b));
        self::assertSame($data, SourceActivityEnvelope::decode($a['envelope'])->data());
        self::assertSame('{"a":null,"b":[],"c":false,"d":"0","e":0}', SourceActivityEnvelope::json(['e' => 0, 'c' => false, 'a' => null, 'd' => '0', 'b' => []]));
    }

    public function test_json_key_order_is_invariant_for_distinct_numeric_looking_object_keys(): void
    {
        $a = ['facts' => [1 => 'one', '01' => 'leading-zero-one', 10 => 'ten', '010' => 'leading-zero-ten']];
        $b = ['facts' => array_reverse($a['facts'], true)];
        self::assertSame(SourceActivityEnvelope::json($a), SourceActivityEnvelope::json($b));
    }

    public function test_json_canonicalization_does_not_mutate_input_or_trim_scalar_strings(): void
    {
        $input = ['z' => ['b' => '  b  ', 'a' => 'a'], 'a' => [2, 1]];
        $before = $input;
        $json = SourceActivityEnvelope::json($input);
        self::assertSame($before, $input);
        self::assertSame('{"a":[2,1],"z":{"a":"a","b":"  b  "}}', $json);
    }

    public function test_review_context_preserves_unknown_codes_signed_authors_evidence_order_and_all_owner_states(): void
    {
        foreach (['unknown', 'core', 'finance', 'marketing', 'vault', 'mixed'] as $owner) {
            $input = [...self::context(), 'whole_owner' => $owner];
            $input['metadata'] = array_reverse($input['metadata'], true);
            $input['evidence'] = array_reverse($input['evidence'], true);
            self::assertSame([...self::context(), 'whole_owner' => $owner], SourceActivityReviewContext::validate($input));
        }
        $empty = [...self::context(), 'evidence' => ['provider_matches' => [], 'interpreted_references' => []]];
        self::assertSame($empty, SourceActivityReviewContext::validate($empty));
    }

    public function test_review_flags_use_exact_string_uniqueness_without_numeric_normalization(): void
    {
        $input = [...self::context(), 'review_flags' => ['0', '00', '1', '01', 'source_activity_review_required']];
        self::assertSame($input, SourceActivityReviewContext::validate($input));
    }

    public static function invalidContexts(): iterable
    {
        foreach (array_keys(self::context()) as $key) {
            $input = self::context();
            unset($input[$key]);
            yield 'missing '.$key => [$input];
        }
        foreach ([
            'role coercion' => ['role', 12], 'role blank' => ['role', ''], 'role leading whitespace' => ['role', ' fixture'],
            'role upper' => ['role', 'Fixture'], 'role too long' => ['role', str_repeat('a', 65)],
            'revision string' => ['revision', '1'], 'revision float' => ['revision', 1.0], 'revision bool' => ['revision', true],
            'revision future' => ['revision', 2], 'revision zero' => ['revision', 0],
            'owner uppercase' => ['whole_owner', 'Core'], 'owner arbitrary' => ['whole_owner', 'other'], 'owner array' => ['whole_owner', []],
            'owner null' => ['whole_owner', null], 'no mandatory flag' => ['review_flags', []],
            'other flags only' => ['review_flags', ['other']], 'nonlist flags' => ['review_flags', ['named' => 'source_activity_review_required']],
            'duplicate flags' => ['review_flags', ['source_activity_review_required', 'source_activity_review_required']],
            'numeric flag' => ['review_flags', ['source_activity_review_required', 12]],
            'boolean flag' => ['review_flags', ['source_activity_review_required', false]],
            'null flag' => ['review_flags', ['source_activity_review_required', null]],
            'object flag' => ['review_flags', ['source_activity_review_required', (object) ['raw' => 'FICTIONAL_RAW_SENTINEL']]],
            'nested raw flag' => ['review_flags', ['source_activity_review_required', ['raw' => 'FICTIONAL_RAW_SENTINEL']]],
            'flag whitespace' => ['review_flags', ['source_activity_review_required', 'has space']],
            'flag too long' => ['review_flags', ['source_activity_review_required', str_repeat('a', 65)]],
            'too many flags' => ['review_flags', ['source_activity_review_required', ...array_map(fn ($n) => 'flag-'.$n, range(1, 20))]],
            'metadata scalar' => ['metadata', 'FICTIONAL_RAW_SENTINEL'], 'metadata null' => ['metadata', null],
            'evidence scalar' => ['evidence', 'FICTIONAL_RAW_SENTINEL'], 'evidence null' => ['evidence', null],
            'raw extra' => ['data', 'FICTIONAL_RAW_SENTINEL'], 'URL extra' => ['url', 'https://fictional.invalid'],
            'placement extra' => ['native_target_id', 12],
        ] as $name => [$key, $value]) {
            yield $name => [[...self::context(), $key => $value]];
        }
        yield 'metadata extra raw' => [[...self::context(), 'metadata' => [...self::metadata(), 'data' => 'FICTIONAL_RAW_SENTINEL']]];
        yield 'metadata numeric ticks' => [[...self::context(), 'metadata' => [...self::metadata(), 'created_at' => 20260102030405006]]];
        yield 'evidence extra raw' => [[...self::context(), 'evidence' => [...self::context()['evidence'], 'data' => 'FICTIONAL_RAW_SENTINEL']]];
        $input = self::context();
        $input['evidence']['provider_matches'][0]['mapping_id'] = '12';
        yield 'evidence mapping coercion' => [$input];
        $input = self::context();
        $input['evidence']['interpreted_references'][0]['mapping_id'] = null;
        yield 'evidence verified without mapping' => [$input];
    }

    #[DataProvider('invalidContexts')]
    public function test_review_context_validation_refuses_untyped_or_raw_expansions_before_any_authority_check(array $input): void
    {
        $this->assertRefused(fn () => SourceActivityReviewContext::validate($input));
    }

    public function test_invalid_ingress_is_sensitive_and_envelope_decodes_to_a_redacted_dto(): void
    {
        foreach ([[SourceActivityEnvelope::class, 'decode'], [SourceActivityEnvelope::class, 'json'], [SourceActivityReviewContext::class, 'validate']] as [$class, $method]) {
            self::assertCount(1, (new ReflectionMethod($class, $method))->getParameters()[0]->getAttributes(SensitiveParameter::class));
        }
        $original = SourceActivityEnvelope::decode(self::envelope('FICTIONAL_RAW_SENTINEL'));
        self::assertStringNotContainsString('FICTIONAL_RAW_SENTINEL', json_encode($original, JSON_THROW_ON_ERROR));
        ob_start();
        var_dump($original);
        $dump = ob_get_clean();
        self::assertStringNotContainsString('FICTIONAL_RAW_SENTINEL', $dump);
        self::assertStringContainsString('[redacted]', $dump);
    }

    private function assertRefused(callable $run): void
    {
        try {
            $run();
        } catch (Throwable $e) {
            self::assertTrue($e instanceof InvalidArgumentException || $e instanceof HttpException, 'Only the contract refusal types are expected.');
            if ($e instanceof HttpException) {
                self::assertSame(422, $e->getStatusCode());
            }
            self::assertContains($e->getMessage(), ['Invalid source activity envelope.', 'Invalid source activity original.', 'Invalid source activity identifier.',
                'Invalid source activity review context.', 'Invalid source activity review flag.', 'Invalid source activity evidence.']);
            // PHPUnit holds data-set input itself; inspect only frames belonging to the contracts.
            $frames = array_filter($e->getTrace(), fn ($frame) => str_starts_with($frame['class'] ?? '', 'Awove\\Core\\Imports\\'));
            self::assertStringNotContainsString('FICTIONAL_RAW_SENTINEL', print_r($frames, true));
            self::assertStringNotContainsString('https://fictional.invalid', print_r($frames, true));

            return;
        }
        self::fail('Malformed activity metadata was accepted.');
    }
}

/** Abort-only pure fixture. It deliberately has no application/provider/database bindings. */
class SourceActivityEnvelopeAbortContainer extends Container
{
    public function abort($code, $message = '', array $headers = []): never
    {
        throw new HttpException($code, $message, null, $headers);
    }
}
