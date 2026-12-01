<?php

namespace Awove\Core\Imports;

use Illuminate\Support\Facades\DB;

/** A real retained column-link occurrence. Neither a provider Asset ID nor a URL container. */
final readonly class ExternalDocumentSource
{
    private function __construct(public array $data) {}

    public static function from(#[\SensitiveParameter] array $input): self
    {
        $keys = ['role', 'kind', 'board_id', 'item_id', 'item_mapping_id', 'original_mapping_id', 'original_revision',
            'column_id', 'source_index', 'remote_provider', 'provider_document_id', 'link_digest'];
        $actualKeys = array_keys($input);
        abort_unless(array_diff($actualKeys, $keys) === [] && array_diff($keys, $actualKeys) === [], 422, 'Invalid external document occurrence.');
        abort_unless($input['kind'] === 'external-document' && $input['source_index'] === 0 && is_int($input['original_revision'])
            && $input['original_revision'] >= 1 && $input['original_revision'] <= 1000000,
            422, 'Invalid external document occurrence.');
        foreach (['role', 'remote_provider'] as $key) {
            $input[$key] = self::token($input[$key]);
        }
        foreach (['board_id', 'item_id', 'column_id'] as $key) {
            $input[$key] = self::opaque($input[$key]);
        }
        foreach (['item_mapping_id', 'original_mapping_id'] as $key) {
            abort_unless(is_int($input[$key]) && $input[$key] > 0, 422, 'Invalid external document parent.');
        }
        if ($input['provider_document_id'] !== null) {
            $input['provider_document_id'] = self::opaque($input['provider_document_id']);
        }
        abort_unless($input['link_digest'] === null || is_string($input['link_digest']) && preg_match('/^[a-f0-9]{64}$/D', $input['link_digest']), 422, 'Invalid external original proof.');

        return new self(array_replace(array_fill_keys($keys, null), $input));
    }

    public function withDigest(string $digest): self
    {
        return self::from([...$this->data, 'link_digest' => Metadata::digest($digest)]);
    }

    private static function token(#[\SensitiveParameter] mixed $value): string
    {
        abort_unless(is_string($value) && strlen($value) <= 64 && preg_match('/^[a-z][a-z0-9-]*$/D', $value), 422, 'Invalid external document role.');

        return $value;
    }

    private static function opaque(#[\SensitiveParameter] mixed $value): string
    {
        abort_unless(is_string($value) && strlen($value) <= 255 && preg_match('/^[A-Za-z0-9_-]+$/D', $value), 422, 'Invalid external Source identifier.');

        return $value;
    }

    public function identity(): array
    {
        return ['board_id' => $this->data['board_id'], 'entity_type' => 'external-document-occurrence', 'entity_id' => $this->data['item_id'],
            'target_role' => 'external-document', 'relation_key' => hash('sha256', json_encode(['column-link:v1', $this->data['column_id'], $this->data['source_index']], JSON_THROW_ON_ERROR))];
    }

    /** Metadata only, before a module loads protected link originals. */
    public function assertCustody(Batch $batch, string $targetType, bool $lock = false): ?Mapping
    {
        $query = Mapping::where(['boundary' => $batch->boundary, 'provider' => $batch->provider, 'source_account' => $batch->source_account, ...$this->identity()]);
        $mapping = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($mapping === null || $mapping->target_type === null && $mapping->target_id === null
            || $mapping->target_type === $targetType && is_string($mapping->target_id) && $mapping->target_id !== '',
            409, 'External document has another custodian.');

        return $mapping;
    }

    public function claim($actor, string $boundary, string $batchId, string $targetType, #[\SensitiveParameter] array $metadata): array
    {
        return DB::transaction(function () use ($actor, $boundary, $batchId, $targetType, $metadata): array {
            $batch = Batch::lockForUpdate()->findOrFail(Metadata::uuid($batchId));
            abort_unless($batch->boundary === $boundary, 409, 'External document boundary changed.');
            $this->assertCustody($batch, $targetType, true);
            $receipt = app(Ledger::class)->claim($actor, $boundary, $batchId, $this->identity(), $metadata);
            $this->assertCustody($batch, $targetType, true);

            return $receipt;
        });
    }
}
