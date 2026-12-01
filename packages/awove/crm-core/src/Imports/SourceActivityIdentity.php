<?php

namespace Awove\Core\Imports;

use InvalidArgumentException;
use SensitiveParameter;

/** Metadata-only event identity. Shape validation is not source verification or authorization. */
final readonly class SourceActivityIdentity
{
    private function __construct(private array $identity) {}

    public static function from(#[SensitiveParameter] array $input): self
    {
        $keys = ['boundary', 'provider', 'source_account', 'board_id', 'event_id', 'revision'];
        if (array_diff(array_keys($input), $keys) !== [] || array_diff($keys, array_keys($input)) !== []
            || ! is_string($input['boundary']) || ! preg_match('/^[a-f0-9]{64}$/D', $input['boundary'])
            || ! is_string($input['provider']) || strlen($input['provider']) > 32 || ! preg_match('/^[a-z][a-z0-9-]*$/D', $input['provider'])
            || ! is_int($input['revision']) || $input['revision'] < 1 || $input['revision'] > 1000000) {
            throw new InvalidArgumentException('Invalid source activity identity.');
        }

        return new self(['boundary' => $input['boundary'], 'provider' => $input['provider'],
            'source_account' => self::opaqueId($input['source_account']), 'board_id' => self::opaqueId($input['board_id']),
            'event_id' => self::opaqueId($input['event_id']), 'revision' => $input['revision']]);
    }

    /** Preserve opaque source identifiers, including negative system-author IDs and leading zeroes. */
    public static function opaqueId(#[SensitiveParameter] mixed $value): string
    {
        if (! is_string($value) || strlen($value) > 255 || ! preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new InvalidArgumentException('Invalid source activity identifier.');
        }

        return $value;
    }

    /** One canonical event family across matches, windows, releases, owners and placements. */
    public function family(): array
    {
        return array_diff_key($this->identity, ['revision' => true]);
    }

    /** A reviewed revision of that family; changed originals cannot masquerade as an unchanged replay. */
    public function versioned(): array
    {
        return $this->identity;
    }
}
