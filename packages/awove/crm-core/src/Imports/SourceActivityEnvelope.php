<?php

namespace Awove\Core\Imports;

use InvalidArgumentException;
use SensitiveParameter;

/** Lossless JSONB-safe storage, not encryption or an interpretation of the original scalar. */
final class SourceActivityEnvelope
{
    public static function encode(SourceActivityOriginals $originals): array
    {
        return ['schema' => 1, 'metadata' => $originals->metadata(), 'data_encoding' => 'base64', 'data' => base64_encode($originals->data())];
    }

    public static function decode(#[SensitiveParameter] array $input): SourceActivityOriginals
    {
        $keys = ['schema', 'metadata', 'data_encoding', 'data'];
        if (array_diff(array_keys($input), $keys) !== [] || array_diff($keys, array_keys($input)) !== []
            || $input['schema'] !== 1 || $input['data_encoding'] !== 'base64' || ! is_array($input['metadata'])
            || ! is_string($input['data']) || strlen($input['data']) > 4 * (int) ceil(SourceActivityOriginals::MAX_DATA_BYTES / 3)) {
            throw new InvalidArgumentException('Invalid source activity envelope.');
        }
        $bytes = base64_decode($input['data'], true);
        if (! is_string($bytes) || base64_encode($bytes) !== $input['data']) {
            throw new InvalidArgumentException('Invalid source activity envelope.');
        }

        return SourceActivityOriginals::from(['metadata' => $input['metadata'], 'data' => $bytes]);
    }

    /** JSONB object ordering may change; original data is always an untouched scalar. */
    public static function json(#[SensitiveParameter] array $value): string
    {
        return json_encode(self::ordered($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function ordered(#[SensitiveParameter] array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::ordered($item);
            }
        }

        return $value;
    }
}
