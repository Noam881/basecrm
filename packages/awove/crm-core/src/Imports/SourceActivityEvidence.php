<?php

namespace Awove\Core\Imports;

use InvalidArgumentException;
use SensitiveParameter;

/** Observed provider membership and separately interpreted references; neither implies exclusive ownership. */
final class SourceActivityEvidence
{
    public const MAX_BYTES = 1048576;

    public static function validate(#[SensitiveParameter] array $input): array
    {
        self::exact($input, ['provider_matches', 'interpreted_references']);
        self::need(is_array($input['provider_matches']) && array_is_list($input['provider_matches']) && count($input['provider_matches']) <= 1581
            && is_array($input['interpreted_references']) && array_is_list($input['interpreted_references']) && count($input['interpreted_references']) <= 1581);
        $out = ['provider_matches' => [], 'interpreted_references' => []];
        $bytes = strlen(json_encode($out, JSON_THROW_ON_ERROR));
        $members = [];
        $proofs = [];
        foreach ($input['provider_matches'] as $member) {
            self::need(is_array($member));
            self::exact($member, ['board_id', 'item_id', 'mapping_id', 'evidence']);
            $board = self::id($member['board_id']);
            $item = self::id($member['item_id']);
            self::mapping($member['mapping_id']);
            self::need(is_array($member['evidence']) && array_is_list($member['evidence']) && count($member['evidence']) >= 1 && count($member['evidence']) <= 100);
            $memberKey = json_encode([$board, $item], JSON_THROW_ON_ERROR);
            self::need(! isset($members[$memberKey]));
            $members[$memberKey] = true;
            $evidence = [];
            foreach ($member['evidence'] as $proof) {
                self::need(is_array($proof));
                self::exact($proof, ['report_sha256', 'selector_index', 'page']);
                self::need(is_string($proof['report_sha256']) && preg_match('/^[a-f0-9]{64}$/D', $proof['report_sha256']) === 1
                    && is_int($proof['selector_index']) && $proof['selector_index'] >= 0 && $proof['selector_index'] <= 1000000
                    && is_int($proof['page']) && $proof['page'] >= 1 && $proof['page'] <= 1000000);
                $proofKey = json_encode([$proof['report_sha256'], $proof['selector_index'], $proof['page']], JSON_THROW_ON_ERROR);
                self::need(! isset($proofs[$proofKey]));
                $proofs[$proofKey] = true;
                $evidence[] = ['report_sha256' => $proof['report_sha256'], 'selector_index' => $proof['selector_index'], 'page' => $proof['page']];
            }
            $value = ['board_id' => $board, 'item_id' => $item, 'mapping_id' => $member['mapping_id'], 'evidence' => $evidence];
            self::budget($bytes, $value, count($out['provider_matches']) > 0);
            $out['provider_matches'][] = $value;
        }
        $references = [];
        foreach ($input['interpreted_references'] as $reference) {
            self::need(is_array($reference));
            self::exact($reference, ['board_id', 'entity_type', 'source_id', 'mapping_id', 'state']);
            $board = self::id($reference['board_id']);
            $source = self::id($reference['source_id']);
            self::mapping($reference['mapping_id']);
            self::need(in_array($reference['entity_type'], ['item', 'board'], true) && in_array($reference['state'], ['verified', 'unresolved'], true)
                && ($reference['state'] === 'verified') === ($reference['mapping_id'] !== null));
            $key = json_encode([$board, $reference['entity_type'], $source], JSON_THROW_ON_ERROR);
            self::need(! isset($references[$key]));
            $references[$key] = true;
            $value = ['board_id' => $board, 'entity_type' => $reference['entity_type'], 'source_id' => $source,
                'mapping_id' => $reference['mapping_id'], 'state' => $reference['state']];
            self::budget($bytes, $value, count($out['interpreted_references']) > 0);
            $out['interpreted_references'][] = $value;
        }

        return $out;
    }

    /** Every mapped provider member/reference must receive native descriptor and current Gate checks. */
    public static function mappingIds(#[SensitiveParameter] array $validated): array
    {
        $validated = self::validate($validated);
        $ids = [];
        foreach (['provider_matches', 'interpreted_references'] as $kind) {
            foreach ($validated[$kind] as $entry) {
                if ($entry['mapping_id'] !== null) {
                    $ids[$entry['mapping_id']] = true;
                }
            }
        }
        $ids = array_keys($ids);
        usort($ids, static fn (int $a, int $b): int => $a <=> $b);

        return $ids;
    }

    private static function exact(#[SensitiveParameter] array $value, array $keys): void
    {
        self::need(array_diff(array_keys($value), $keys) === [] && array_diff($keys, array_keys($value)) === []);
    }

    private static function id(#[SensitiveParameter] mixed $value): string
    {
        try {
            return SourceActivityIdentity::opaqueId($value);
        } catch (InvalidArgumentException) {
            self::invalid();
        }
    }

    private static function mapping(#[SensitiveParameter] mixed $value): void
    {
        self::need($value === null || is_int($value) && $value > 0);
    }

    private static function budget(int &$bytes, array $value, bool $comma): void
    {
        // Objects contain only already validated ASCII IDs, digests and integers.
        $bytes += strlen(json_encode($value, JSON_THROW_ON_ERROR)) + ($comma ? 1 : 0);
        self::need($bytes <= self::MAX_BYTES);
    }

    private static function need(bool $ok): void
    {
        if (! $ok) {
            self::invalid();
        }
    }

    private static function invalid(): never
    {
        abort(422, 'Invalid source activity evidence.');
    }
}
