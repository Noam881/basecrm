<?php

namespace Tests\Unit;

use Awove\Core\Imports\SourceActivityIdentity;
use Awove\Core\Imports\SourceActivityOriginals;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;

/** Shared Core contracts only: no application, environment, database, storage or source transport. */
class SourceActivityOriginalsTest extends TestCase
{
    private function metadata(): array
    {
        return ['id' => 'event-fictional_A1', 'event' => 'PreviouslyUnknown_EVENT-1', 'entity' => 'LegacyEntity-X',
            'user_id' => '-4', 'created_at' => '00000000000000001', 'account_id' => 'account-fictional'];
    }

    private function identity(): array
    {
        return ['boundary' => str_repeat('a', 64), 'provider' => 'fixture-source', 'source_account' => 'account-fictional',
            'board_id' => 'board-fictional', 'event_id' => 'event-fictional_A1', 'revision' => 1];
    }

    public static function exactStrings(): array
    {
        return [
            'empty String is observed data' => [''],
            'whitespace is not trimmed' => [" \t\r\n  "],
            'literal JSON null stays a String' => ['null'],
            'arbitrary non-JSON is supported' => ['{not-json: fictional original text'],
            'JSON is never parsed or normalized' => [' {"decimal":123456789012345678901234567890.0012300,"escaped":"\\u0041","repeat":1,"repeat":2} '],
            'Unicode stays byte exact' => ["Fictional original שלום 😀 e\u{0301}"],
            'NUL is a valid UTF-8 data byte' => ["fictional\0original\r\n"],
            'HTML stays an opaque original' => ['<script>fictional text only</script>'],
        ];
    }

    #[DataProvider('exactStrings')]
    public function test_preserves_the_exact_nonnull_string_and_canonical_metadata(string $raw): void
    {
        $metadata = $this->metadata();
        $input = ['data' => $raw, 'metadata' => array_reverse($metadata, true)];
        $original = SourceActivityOriginals::from($input);

        self::assertSame($raw, $original->data());
        self::assertSame($metadata, $original->metadata());
        self::assertSame(['metadata' => $metadata, 'data' => $raw], $original->original());
        self::assertSame(['id', 'event', 'entity', 'user_id', 'created_at', 'account_id'], array_keys($original->metadata()));
    }

    public function test_accepts_exact_byte_limits_without_using_character_count_as_the_limit(): void
    {
        foreach ([str_repeat('x', 1048576), str_repeat('א', 524288)] as $raw) {
            self::assertSame(1048576, strlen($raw));
            self::assertSame($raw, SourceActivityOriginals::from(['metadata' => $this->metadata(), 'data' => $raw])->data());
        }

        foreach ([str_repeat('x', 1048577), str_repeat('א', 524289)] as $raw) {
            $this->assertInvalidOriginal(['metadata' => $this->metadata(), 'data' => $raw]);
        }
    }

    public function test_preserves_opaque_ids_unknown_codes_source_actor_and_all_17_tick_digits(): void
    {
        $metadata = ['id' => '0000007_-', 'event' => 'Unrecognized_EVENT-9', 'entity' => 'UnknownEntity-1',
            'user_id' => '-4', 'created_at' => '99999999999999999', 'account_id' => '0000042'];
        $original = SourceActivityOriginals::from(['metadata' => $metadata, 'data' => 'opaque']);
        self::assertSame($metadata, $original->metadata());

        $metadata['created_at'] = '00000000000000000';
        foreach (['id', 'user_id', 'account_id'] as $key) {
            $metadata[$key] = str_repeat('a', 255);
        }
        $metadata['event'] = str_repeat('E', 128);
        $metadata['entity'] = str_repeat('N', 128);
        self::assertSame($metadata, SourceActivityOriginals::from(['metadata' => $metadata, 'data' => ''])->metadata());
    }

    public static function invalidOriginals(): array
    {
        $cases = ['missing-metadata', 'missing-data', 'extra-top-key', 'metadata-null', 'metadata-object', 'metadata-list',
            'missing-metadata-key', 'extra-metadata-key', 'data-null', 'data-integer', 'data-float', 'data-boolean',
            'data-array', 'data-object', 'ticks-short', 'ticks-long', 'ticks-integer', 'ticks-float', 'ticks-ISO',
            'ticks-signed', 'event-leading-digit', 'event-space', 'event-long', 'entity-leading-underscore', 'entity-URL', 'entity-long'];
        foreach (['id', 'user_id', 'account_id', 'event', 'entity', 'created_at'] as $key) {
            foreach (['empty', 'long', 'integer', 'float', 'boolean', 'null', 'space', 'unicode', 'NUL'] as $kind) {
                $cases[] = $key.':'.$kind;
            }
        }

        return array_combine($cases, array_map(static fn ($case) => [$case], $cases));
    }

    #[DataProvider('invalidOriginals')]
    public function test_refuses_missing_extra_malformed_or_coerced_original_fields(string $case): void
    {
        $input = ['metadata' => $this->metadata(), 'data' => 'fictional original'];
        switch ($case) {
            case 'missing-metadata': unset($input['metadata']);
                break;
            case 'missing-data': unset($input['data']);
                break;
            case 'extra-top-key': $input['body'] = 'fictional unauthorized alias';
                break;
            case 'metadata-null': $input['metadata'] = null;
                break;
            case 'metadata-object': $input['metadata'] = (object) $input['metadata'];
                break;
            case 'metadata-list': $input['metadata'] = array_values($input['metadata']);
                break;
            case 'missing-metadata-key': unset($input['metadata']['entity']);
                break;
            case 'extra-metadata-key': $input['metadata']['board_id'] = 'board-fictional';
                break;
            case 'data-null': $input['data'] = null;
                break;
            case 'data-integer': $input['data'] = 1;
                break;
            case 'data-float': $input['data'] = 1.25;
                break;
            case 'data-boolean': $input['data'] = false;
                break;
            case 'data-array': $input['data'] = [];
                break;
            case 'data-object': $input['data'] = (object) [];
                break;
            case 'ticks-short': $input['metadata']['created_at'] = str_repeat('1', 16);
                break;
            case 'ticks-long': $input['metadata']['created_at'] = str_repeat('1', 18);
                break;
            case 'ticks-integer': $input['metadata']['created_at'] = 17000000000000001;
                break;
            case 'ticks-float': $input['metadata']['created_at'] = 17000000000000001.0;
                break;
            case 'ticks-ISO': $input['metadata']['created_at'] = '2024-01-01T00:00:00Z';
                break;
            case 'ticks-signed': $input['metadata']['created_at'] = '-0000000000000001';
                break;
            case 'event-leading-digit': $input['metadata']['event'] = '1event';
                break;
            case 'event-space': $input['metadata']['event'] = 'unknown event';
                break;
            case 'event-long': $input['metadata']['event'] = str_repeat('E', 129);
                break;
            case 'entity-leading-underscore': $input['metadata']['entity'] = '_entity';
                break;
            case 'entity-URL': $input['metadata']['entity'] = 'https://fictional.example.test';
                break;
            case 'entity-long': $input['metadata']['entity'] = str_repeat('E', 129);
                break;
            default:
                [$key, $kind] = explode(':', $case, 2);
                $input['metadata'][$key] = match ($kind) {
                    'empty' => '', 'long' => str_repeat('a', 256), 'integer' => 1, 'float' => 1.0, 'boolean' => true,
                    'null' => null, 'space' => 'fictional id', 'unicode' => 'מזהה', 'NUL' => "fictional\0id",
                };
        }

        $this->assertInvalidOriginal($input);
    }

    public static function invalidUtf8(): array
    {
        return ['lone continuation byte' => ["\x80"], 'overlong sequence' => ["\xC0\xAF"],
            'surrogate' => ["\xED\xA0\x80"], 'above Unicode maximum' => ["\xF4\x90\x80\x80"]];
    }

    #[DataProvider('invalidUtf8')]
    public function test_refuses_invalid_utf8_without_treating_valid_nul_as_unavailable(string $raw): void
    {
        $this->assertInvalidOriginal(['metadata' => $this->metadata(), 'data' => $raw]);
    }

    public function test_input_references_and_returned_arrays_cannot_mutate_an_accepted_original(): void
    {
        $id = 'event-fictional_A1';
        $raw = "fictional\0original";
        $metadata = $this->metadata();
        $metadata['id'] = &$id;
        $input = ['metadata' => $metadata, 'data' => &$raw];
        $original = SourceActivityOriginals::from($input);
        $expected = ['metadata' => $this->metadata(), 'data' => "fictional\0original"];

        $id = 'changed-event';
        $raw = 'changed original';
        $input['metadata']['event'] = 'changedEvent';
        $returnedMetadata = $original->metadata();
        $returnedMetadata['account_id'] = 'changed-account';
        $returnedOriginal = $original->original();
        $returnedOriginal['metadata']['entity'] = 'changedEntity';
        $returnedOriginal['data'] = 'changed returned data';

        self::assertSame($expected, $original->original());
    }

    public function test_json_debug_dump_and_export_do_not_disclose_the_original_data(): void
    {
        $sentinel = 'FICTIONAL_SOURCE_DATA_DO_NOT_DUMP_671';
        $original = SourceActivityOriginals::from(['metadata' => $this->metadata(), 'data' => "\0 \n".$sentinel.' {not-json}']);

        self::assertSame(['metadata' => $this->metadata()], $original->jsonSerialize());
        self::assertSame(['metadata' => $this->metadata()], json_decode(json_encode($original, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR));
        foreach ([$original->__debugInfo(), print_r($original, true), var_export($original, true)] as $debug) {
            self::assertStringNotContainsString($sentinel, is_array($debug) ? json_encode($debug, JSON_THROW_ON_ERROR) : $debug);
        }
        ob_start();
        try {
            var_dump($original);
            $dump = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertIsString($dump);
        self::assertStringNotContainsString($sentinel, $dump);
        self::assertStringContainsString('SensitiveParameterValue', var_export($original, true));
        self::assertCount(1, (new ReflectionMethod(SourceActivityOriginals::class, 'from'))->getParameters()[0]->getAttributes(SensitiveParameter::class));
    }

    public function test_serialization_is_forbidden_with_one_fixed_non_source_message(): void
    {
        $message = null;
        foreach (['FICTIONAL_SERIALIZE_SENTINEL_A', 'FICTIONAL_SERIALIZE_SENTINEL_B'] as $raw) {
            $original = SourceActivityOriginals::from(['metadata' => $this->metadata(), 'data' => $raw]);
            try {
                serialize($original);
                self::fail('Source originals must not enter PHP serialized payloads.');
            } catch (LogicException $exception) {
                self::assertNotSame('', $exception->getMessage());
                self::assertStringNotContainsString($raw, $exception->getMessage());
                if ($message !== null) {
                    self::assertSame($message, $exception->getMessage());
                }
                $message = $exception->getMessage();
            }
        }
    }

    public function test_invalid_original_messages_are_fixed_and_do_not_disclose_supplied_values(): void
    {
        $messages = [];
        foreach (['FICTIONAL_INVALID_SENTINEL_A', 'FICTIONAL_INVALID_SENTINEL_B'] as $sentinel) {
            $input = ['metadata' => [...$this->metadata(), 'id' => $sentinel.' invalid'], 'data' => $sentinel];
            $exception = $this->assertInvalidOriginal($input);
            $messages[] = $exception->getMessage();
            self::assertNotSame('', $exception->getMessage());
            self::assertStringNotContainsString($sentinel, $exception->getMessage());
        }
        self::assertSame($messages[0], $messages[1]);
    }

    public function test_identity_is_canonical_and_revision_does_not_change_its_event_family(): void
    {
        $input = $this->identity();
        $identity = SourceActivityIdentity::from(array_reverse($input, true));
        $family = array_diff_key($input, ['revision' => true]);

        self::assertSame($family, $identity->family());
        self::assertSame($input, $identity->versioned());
        self::assertSame(['boundary', 'provider', 'source_account', 'board_id', 'event_id'], array_keys($identity->family()));
        $newRevision = SourceActivityIdentity::from([...$input, 'revision' => 1000000]);
        self::assertSame($identity->family(), $newRevision->family());
        self::assertNotSame($identity->versioned(), $newRevision->versioned());
    }

    public static function differentFamilyParts(): array
    {
        return ['boundary' => ['boundary', str_repeat('b', 64)], 'provider' => ['provider', 'another-fixture'],
            'account' => ['source_account', 'another-account'], 'board' => ['board_id', 'another-board'],
            'event' => ['event_id', 'another-event']];
    }

    #[DataProvider('differentFamilyParts')]
    public function test_each_scope_component_is_part_of_the_canonical_event_family(string $key, string $value): void
    {
        $input = $this->identity();
        self::assertNotSame(SourceActivityIdentity::from($input)->family(), SourceActivityIdentity::from([...$input, $key => $value])->family());
    }

    public function test_identity_preserves_opaque_ids_and_is_immutable_through_references_and_accessors(): void
    {
        $board = '0000-board';
        $input = [...$this->identity(), 'source_account' => '-4', 'event_id' => '0000-event'];
        $input['board_id'] = &$board;
        $identity = SourceActivityIdentity::from($input);
        $expected = [...$this->identity(), 'source_account' => '-4', 'board_id' => '0000-board', 'event_id' => '0000-event'];
        $board = 'changed-board';
        $input['provider'] = 'changed-provider';
        $family = $identity->family();
        $family['event_id'] = 'changed-event';
        $versioned = $identity->versioned();
        $versioned['revision'] = 2;
        self::assertSame($expected, $identity->versioned());

        $max = [...$this->identity(), 'provider' => 'p'.str_repeat('x', 31)];
        foreach (['source_account', 'board_id', 'event_id'] as $key) {
            $max[$key] = str_repeat('a', 255);
        }
        self::assertSame($max, SourceActivityIdentity::from($max)->versioned());
    }

    public static function invalidIdentities(): array
    {
        $cases = ['missing', 'boundary-short', 'boundary-long', 'boundary-uppercase', 'boundary-nonhex',
            'provider-empty', 'provider-leading-digit', 'provider-uppercase', 'provider-underscore', 'provider-long',
            'revision-zero', 'revision-negative', 'revision-large', 'revision-string', 'revision-float', 'revision-boolean'];
        foreach (['source_account', 'board_id', 'event_id'] as $key) {
            foreach (['empty', 'long', 'integer', 'float', 'boolean', 'null', 'space', 'unicode'] as $kind) {
                $cases[] = $key.':'.$kind;
            }
        }
        foreach (['data', 'metadata', 'matched_item_id', 'all_matched_source_item_ids', 'window', 'owner', 'native_id', 'release', 'placement'] as $key) {
            $cases[] = 'extra:'.$key;
        }

        return array_combine($cases, array_map(static fn ($case) => [$case], $cases));
    }

    #[DataProvider('invalidIdentities')]
    public function test_identity_refuses_coercions_and_unrelated_ownership_or_placement_keys(string $case): void
    {
        $input = $this->identity();
        switch ($case) {
            case 'missing': unset($input['board_id']);
                break;
            case 'boundary-short': $input['boundary'] = str_repeat('a', 63);
                break;
            case 'boundary-long': $input['boundary'] = str_repeat('a', 65);
                break;
            case 'boundary-uppercase': $input['boundary'] = str_repeat('A', 64);
                break;
            case 'boundary-nonhex': $input['boundary'] = str_repeat('z', 64);
                break;
            case 'provider-empty': $input['provider'] = '';
                break;
            case 'provider-leading-digit': $input['provider'] = '1fixture';
                break;
            case 'provider-uppercase': $input['provider'] = 'Fixture';
                break;
            case 'provider-underscore': $input['provider'] = 'fixture_source';
                break;
            case 'provider-long': $input['provider'] = str_repeat('p', 33);
                break;
            case 'revision-zero': $input['revision'] = 0;
                break;
            case 'revision-negative': $input['revision'] = -1;
                break;
            case 'revision-large': $input['revision'] = 1000001;
                break;
            case 'revision-string': $input['revision'] = '1';
                break;
            case 'revision-float': $input['revision'] = 1.0;
                break;
            case 'revision-boolean': $input['revision'] = true;
                break;
            default:
                [$key, $kind] = explode(':', $case, 2);
                if ($key === 'extra') {
                    $input[$kind] = 'fictional-unaccepted-context';
                } else {
                    $input[$key] = match ($kind) {
                        'empty' => '', 'long' => str_repeat('a', 256), 'integer' => 1, 'float' => 1.0,
                        'boolean' => true, 'null' => null, 'space' => 'fictional id', 'unicode' => 'מזהה',
                    };
                }
        }
        $this->expectException(InvalidArgumentException::class);
        SourceActivityIdentity::from($input);
    }

    public function test_assert_identity_checks_only_the_account_and_event_available_in_original_metadata(): void
    {
        $original = SourceActivityOriginals::from(['metadata' => $this->metadata(), 'data' => 'opaque']);
        $original->assertIdentity(SourceActivityIdentity::from($this->identity()));
        $original->assertIdentity(SourceActivityIdentity::from([...$this->identity(), 'boundary' => str_repeat('b', 64),
            'provider' => 'another-fixture', 'board_id' => 'another-board', 'revision' => 2]));
        self::assertSame($this->metadata(), $original->metadata());

        foreach (['source_account', 'event_id'] as $key) {
            try {
                $original->assertIdentity(SourceActivityIdentity::from([...$this->identity(), $key => 'FICTIONAL_FOREIGN_SENTINEL']));
                self::fail('A foreign account or event identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString('FICTIONAL_FOREIGN_SENTINEL', $exception->getMessage());
            }
        }
    }

    public function test_identity_validation_messages_do_not_include_rejected_values(): void
    {
        $messages = [];
        foreach (['FICTIONAL_IDENTITY_SENTINEL_A', 'FICTIONAL_IDENTITY_SENTINEL_B'] as $sentinel) {
            try {
                SourceActivityIdentity::from([...$this->identity(), 'board_id' => $sentinel.' invalid']);
                self::fail('An invalid identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
                self::assertStringNotContainsString($sentinel, $exception->getMessage());
                $messages[] = $exception->getMessage();
            }
        }
        self::assertSame($messages[0], $messages[1]);
    }

    private function assertInvalidOriginal(array $input): InvalidArgumentException
    {
        try {
            SourceActivityOriginals::from($input);
        } catch (InvalidArgumentException $exception) {
            self::assertTrue(true);

            return $exception;
        }
        self::fail('An invalid source activity original was accepted.');
    }
}
