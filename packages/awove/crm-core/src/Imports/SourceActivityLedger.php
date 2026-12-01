<?php

namespace Awove\Core\Imports;

use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** One metadata-only Ledger mapping across all source-activity custodians; no destination reads or writers. */
final class SourceActivityLedger
{
    public const TARGET_ROLE = 'source-activity';

    public const RELATION_KEY = 'canonical';

    public function __construct(private Ledger $ledger) {}

    public function source(SourceActivityIdentity $identity): array
    {
        $family = $identity->family();

        return ['board_id' => $family['board_id'], 'entity_type' => 'activity-event', 'entity_id' => $family['event_id'],
            'target_role' => self::TARGET_ROLE, 'relation_key' => self::RELATION_KEY];
    }

    /** Must run before a module loads any retained raw destination, including for aliases and replays. */
    public function assertCustody(Batch $batch, SourceActivityIdentity $identity, string $targetType, bool $lock = false): ?Mapping
    {
        $family = $identity->family();
        Metadata::token($targetType, 64, true);
        abort_unless($family['boundary'] === $batch->boundary && $family['provider'] === $batch->provider
            && $family['source_account'] === $batch->source_account, 409, 'Source activity account or boundary changed.');
        $query = Mapping::where(['boundary' => $batch->boundary, 'provider' => $batch->provider, 'source_account' => $batch->source_account, ...$this->source($identity)]);
        $mapping = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($mapping === null || $mapping->target_type === null && $mapping->target_id === null
            || $mapping->target_type === $targetType && is_string($mapping->target_id) && $mapping->target_id !== '',
            409, 'Source activity is retained by another custodian.');

        return $mapping;
    }

    /** Existing unique mapping/reservation semantics serialize claims; this adds no event table or lock system. */
    public function claim($actor, string $boundary, string $batchId, SourceActivityIdentity $identity, string $targetType, #[SensitiveParameter] array $metadata): array
    {
        return DB::transaction(function () use ($actor, $boundary, $batchId, $identity, $targetType, $metadata): array {
            $batch = Batch::lockForUpdate()->findOrFail(Metadata::uuid($batchId));
            abort_unless($batch->boundary === $boundary && ($metadata['revision'] ?? null) === $identity->versioned()['revision'],
                409, 'Source activity revision or boundary changed.');
            $this->assertCustody($batch, $identity, $targetType, true);
            $receipt = $this->ledger->claim($actor, $boundary, $batchId, $this->source($identity), $metadata);
            // A competing module may have created the initially absent mapping. Refuse inside this transaction,
            // so a cross-target race cannot poison its verified mapping with a conflict receipt.
            $this->assertCustody($batch, $identity, $targetType, true);

            return $receipt;
        });
    }
}
