<?php

namespace Awove\Core\Imports;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use SensitiveParameter;
use SensitiveParameterValue;

/** Exact opaque String! original, never an HTML body, column cell or native CRM action. */
final readonly class SourceActivityOriginals implements JsonSerializable
{
    public const MAX_DATA_BYTES = 1048576;

    public const EXPORT_HEADER = "Generated source activity original — created by Base CRM, not a CRM action.\n\n";

    private function __construct(private array $sourceMetadata, private SensitiveParameterValue $sourceData) {}

    public static function from(#[SensitiveParameter] array $input): self
    {
        if (array_diff(array_keys($input), ['metadata', 'data']) !== [] || array_diff(['metadata', 'data'], array_keys($input)) !== []
            || ! is_array($input['metadata']) || ! is_string($input['data']) || strlen($input['data']) > self::MAX_DATA_BYTES
            || ! mb_check_encoding($input['data'], 'UTF-8')) {
            self::invalid();
        }
        $metadata = $input['metadata'];
        $keys = ['id', 'event', 'entity', 'user_id', 'created_at', 'account_id'];
        if (array_diff(array_keys($metadata), $keys) !== [] || array_diff($keys, array_keys($metadata)) !== []
            || ! is_string($metadata['event']) || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,127}$/D', $metadata['event'])
            || ! is_string($metadata['entity']) || ! preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,127}$/D', $metadata['entity'])
            || ! is_string($metadata['created_at']) || ! preg_match('/^[0-9]{17}$/D', $metadata['created_at'])) {
            self::invalid();
        }

        return new self(['id' => SourceActivityIdentity::opaqueId($metadata['id']), 'event' => $metadata['event'], 'entity' => $metadata['entity'],
            'user_id' => SourceActivityIdentity::opaqueId($metadata['user_id']), 'created_at' => $metadata['created_at'],
            'account_id' => SourceActivityIdentity::opaqueId($metadata['account_id'])], new SensitiveParameterValue($input['data']));
    }

    public function metadata(): array
    {
        return $this->sourceMetadata;
    }

    /** Explicit protected-reader/writer access only; the DTO itself grants no permission. */
    public function data(): string
    {
        return $this->sourceData->getValue();
    }

    /** Explicit original export. Never pass this to a generic model or initial-page serializer. */
    public function original(): array
    {
        return ['metadata' => $this->metadata(), 'data' => $this->data()];
    }

    /** Board/provider/context, membership and all native Gates remain the source policy's responsibility. */
    public function assertIdentity(SourceActivityIdentity $identity): void
    {
        $family = $identity->family();
        if ($family['source_account'] !== $this->sourceMetadata['account_id'] || $family['event_id'] !== $this->sourceMetadata['id']) {
            throw new InvalidArgumentException('Source activity identity does not match the original.');
        }
    }

    public function jsonSerialize(): array
    {
        return ['metadata' => $this->metadata()];
    }

    public function __debugInfo(): array
    {
        return ['metadata' => $this->metadata(), 'data' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('Source activity originals require an explicit protected export.');
    }

    private static function invalid(): never
    {
        throw new InvalidArgumentException('Invalid source activity original.');
    }
}
