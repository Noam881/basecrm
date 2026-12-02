<?php

namespace Awove\Vault\Imports;

use App\Integrations\Monday\ReadOnlyClient;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Metadata;
use Awove\Core\Imports\Runtime;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityReviewContext;
use Awove\Core\Installation;

/** Deployment-owned metadata only. No path, event, customer or authority is selected by a caller. */
final class MondayActivityCatalog
{
    public const ROLE = 'monday-pending-review';

    private ?array $manifest = null;

    private array $pages = [];

    private array $index = [];

    private string $path;

    private string $hash;

    private array $stamp;

    public function data(): array
    {
        if ($this->manifest !== null) {
            $this->current();

            return $this->manifest;
        }
        $this->path = PrivateFile::path('vault.monday_activity_catalog_file');
        $this->hash = Metadata::digest(config('vault.monday_activity_catalog_sha256'));
        $this->stamp = self::stamp($this->path);
        $bytes = self::read($this->path, 8388608);
        abort_unless($this->stamp === self::stamp($this->path), 503);
        abort_unless(hash_equals($this->hash, hash('sha256', $bytes)), 503);
        $m = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        Metadata::exact($m, ['version', 'approved', 'installation_id', 'boundary', 'provider', 'account_id', 'api_version', 'code_revision', 'mapping_revision', 'plan_revision', 'batch_key', 'identity_mapping_id', 'total', 'shards']);
        abort_unless(in_array($m['version'], [1, 2], true) && $m['approved'] === true && $m['installation_id'] === Installation::manifest()['id']
            && $m['provider'] === 'monday' && $m['api_version'] === ReadOnlyClient::API_VERSION && $m['boundary'] === Runtime::current()['boundary']
            && is_int($m['identity_mapping_id']) && $m['identity_mapping_id'] > 0 && is_int($m['total']) && $m['total'] > 0 && $m['total'] <= 50000
            && is_array($m['shards']) && array_is_list($m['shards']) && count($m['shards']) > 0 && count($m['shards']) <= 5000
            && is_string($m['code_revision']) && preg_match('/^[a-f0-9]{40}$/D', $m['code_revision']), 503);
        Metadata::opaque($m['account_id']);
        Metadata::digest($m['mapping_revision']);
        Metadata::digest($m['plan_revision']);
        Metadata::uuid($m['batch_key']);
        $files = $requestKeys = [];
        foreach ($m['shards'] as $i => $s) {
            $keys = ['file', 'sha256', 'board_id', 'item_id', 'from', 'to', 'page', 'limit', 'board_mapping_id', 'event_keys', 'request_keys'];
            Metadata::exact($s, $m['version'] === 1 ? $keys : [...$keys, 'selector_kind', 'selector_evidence']);
            $this->selector($m['version'], $s);
            abort_unless(is_string($s['file']) && preg_match('/^activity-[a-f0-9]{16}\.json$/D', $s['file']) && ! isset($files[$s['file']])
                && is_int($s['page']) && $s['page'] > 0 && $s['page'] <= 10000 && is_int($s['limit']) && $s['limit'] > 0 && $s['limit'] <= 100
                && is_int($s['board_mapping_id']) && $s['board_mapping_id'] > 0 && is_array($s['event_keys']) && array_is_list($s['event_keys'])
                && count($s['event_keys']) > 0 && count($s['event_keys']) <= $s['limit']
                && is_array($s['request_keys']) && array_is_list($s['request_keys']) && count($s['request_keys']) === count($s['event_keys']), 503);
            Metadata::opaque($s['board_id']);
            foreach (['from', 'to'] as $key) {
                abort_unless(is_string($s[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $s[$key]), 503);
            }
            abort_unless($s['from'] < $s['to'], 503);
            Metadata::digest($s['sha256']);
            $files[$s['file']] = true;
            $pageKeys = [];
            foreach ($s['request_keys'] as $position => $uuid) {
                Metadata::uuid($uuid);
                $key = $s['event_keys'][$position];
                Metadata::digest($key);
                abort_if(isset($pageKeys[$key]), 503);
                $pageKeys[$key] = true;
                abort_unless(! isset($requestKeys[$uuid]) || $requestKeys[$uuid] === $key, 503);
                $requestKeys[$uuid] = $key;
                if (isset($this->index[$key])) {
                    // A provider-filter match may repeat the same event on another complete page.
                    // It must retain the one canonical identity, UUID, board context and original.
                    $prior = $m['shards'][$this->index[$key]];
                    $priorPosition = array_search($key, $prior['event_keys'], true);
                    abort_unless($prior['board_id'] === $s['board_id'] && $prior['board_mapping_id'] === $s['board_mapping_id']
                        && $prior['request_keys'][$priorPosition] === $uuid, 503);
                } else {
                    $this->index[$key] = $i;
                }
            }
        }
        abort_unless(count($this->index) === $m['total'], 503);
        $this->manifest = $m;

        return $m;
    }

    public function page(int $index): array
    {
        $m = $this->data();
        abort_unless(isset($m['shards'][$index]), 503);
        $s = $m['shards'][$index];
        $path = dirname($this->path).'/'.$s['file'];
        $bytes = self::read($path, 2097152);
        abort_unless(hash_equals($s['sha256'], hash('sha256', $bytes)), 503);
        if (isset($this->pages[$index])) {
            return $this->pages[$index];
        }
        $page = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        Metadata::exact($page, ['version', 'events']);
        abort_unless($page['version'] === 1 && is_array($page['events']) && array_is_list($page['events']) && count($page['events']) === count($s['event_keys']), 503);
        $uuids = [];
        foreach ($page['events'] as $i => $event) {
            Metadata::exact($event, ['request_key', 'context']);
            $uuid = Metadata::uuid($event['request_key']);
            abort_unless(! isset($uuids[$uuid]) && $uuid === $s['request_keys'][$i], 503);
            $uuids[$uuid] = true;
            $context = SourceActivityReviewContext::validate($event['context']);
            abort_unless($context['role'] === self::ROLE && $context['whole_owner'] === 'unknown'
                && in_array('migration_pending_review', $context['review_flags'], true)
                && in_array('whole_owner_unclassified', $context['review_flags'], true)
                && $context['metadata']['account_id'] === $m['account_id']
                && self::key($s['board_id'], $context['metadata']['id']) === $s['event_keys'][$i], 503);
            $boardSelector = $m['version'] === 2 && $s['selector_kind'] === 'board';
            $members = $context['evidence']['provider_matches'];
            $match = array_filter($members, fn ($r) => $r['board_id'] === $s['board_id'] && ($boardSelector || $r['item_id'] === $s['item_id']));
            if ($boardSelector && $members === []) {
                // Absence of provider matches is explicit, never a fake Board-as-Item match.
                abort_unless(in_array('board_observed_no_selected_item_match', $context['review_flags'], true), 503);
            } else {
                abort_unless($match !== [], 503);
            }
            $firstPage = $this->index[$s['event_keys'][$i]];
            if ($firstPage !== $index) {
                $firstPosition = array_search($s['event_keys'][$i], $m['shards'][$firstPage]['event_keys'], true);
                $original = $this->page($firstPage)['events'][$firstPosition];
                abort_unless(SourceActivityEnvelope::json($original['context']) === SourceActivityEnvelope::json($context), 503);
            }
            $page['events'][$i]['context'] = $context;
        }

        if ($m['version'] === 2 && $s['selector_kind'] === 'board') {
            $metadata = array_map(fn ($entry) => $entry['context']['metadata'], $page['events']);
            abort_unless(hash_equals($s['selector_evidence']['metadata_sha256'], hash('sha256', SourceActivityEnvelope::json($metadata))), 503);
        }

        return $this->pages[$index] = $page;
    }

    public function event(string $board, string $event): ?array
    {
        $this->data();
        $key = self::key($board, $event);
        if (! isset($this->index[$key])) {
            return null;
        }
        $i = $this->index[$key];
        $page = $this->page($i);
        foreach ($page['events'] as $entry) {
            if ($entry['context']['metadata']['id'] === $event) {
                return ['page_index' => $i, ...$entry];
            }
        }
        abort(503);
    }

    public function assertBatch(Batch $batch): void
    {
        $m = $this->data();
        abort_unless($batch->boundary === $m['boundary'] && $batch->id === $m['batch_key'] && $batch->provider === $m['provider']
            && $batch->source_account === $m['account_id'] && $batch->code_revision === $m['code_revision']
            && $batch->mapping_revision === $m['mapping_revision'] && $batch->plan_revision === $m['plan_revision'], 409);
    }

    public function locator(string $key): ?array
    {
        $m = $this->data();
        if (! isset($this->index[$key])) {
            return null;
        }
        $page = $this->index[$key];
        $position = array_search($key, $m['shards'][$page]['event_keys'], true);

        return ['page' => $page, 'request_key' => $m['shards'][$page]['request_keys'][$position]];
    }

    public function keys(): array
    {
        $this->data();

        return array_keys($this->index);
    }

    /** A bounded metadata lookup keeps current configuration and runtime checks around the whole chunk. */
    public function locators(array $keys): array
    {
        abort_unless(array_is_list($keys) && count($keys) <= 500, 503);
        foreach ($keys as $key) {
            Metadata::digest($key);
        }
        $m = $this->data();
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = null;
            if (isset($this->index[$key])) {
                $page = $this->index[$key];
                $position = array_search($key, $m['shards'][$page]['event_keys'], true);
                $result[$key] = ['page' => $page, 'request_key' => $m['shards'][$page]['request_keys'][$position]];
            }
        }
        $this->current();

        return $result;
    }

    public function hash(): string
    {
        $this->data();

        return $this->hash;
    }

    public function directory(): string
    {
        $this->data();

        return dirname($this->path);
    }

    public static function key(string $board, string $id): string
    {
        return hash('sha256', SourceActivityEnvelope::json([$board, $id]));
    }

    /** A pinned census selector is not an Item, interpreted payload reference or business owner. */
    private function selector(int $version, array $shard): void
    {
        if ($version === 1 || ($shard['selector_kind'] ?? null) === 'item') {
            Metadata::opaque($shard['item_id']);
            abort_unless($version === 1 || $shard['selector_evidence'] === null, 503);

            return;
        }
        abort_unless($shard['selector_kind'] === 'board' && $shard['item_id'] === null && is_array($shard['selector_evidence']), 503);
        $evidence = $shard['selector_evidence'];
        Metadata::exact($evidence, ['kind', 'report_sha256', 'metadata_sha256']);
        abort_unless($evidence['kind'] === 'board-census', 503);
        Metadata::digest($evidence['report_sha256']);
        Metadata::digest($evidence['metadata_sha256']);
    }

    private function current(): void
    {
        abort_unless(PrivateFile::path('vault.monday_activity_catalog_file') === $this->path
            && config('vault.monday_activity_catalog_sha256') === $this->hash
            && self::stamp($this->path) === $this->stamp
            && $this->manifest['boundary'] === Runtime::current()['boundary'], 409);
    }

    private static function stamp(string $path): array
    {
        clearstatcache(true, $path);
        $s = lstat($path);
        abort_unless(is_array($s) && ! is_link($path) && $s['uid'] === posix_geteuid() && ($s['mode'] & 0077) === 0, 503);

        return array_intersect_key($s, array_flip(['dev', 'ino', 'mode', 'nlink', 'uid', 'size', 'mtime', 'ctime']));
    }

    private static function read(string $path, int $maximum): string
    {
        clearstatcache(true, $path);
        $stat = lstat($path);
        abort_unless(is_array($stat) && ($stat['mode'] & 0170000) === 0100000 && ($stat['mode'] & 0077) === 0
            && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1 && realpath($path) === $path && $stat['size'] > 0 && $stat['size'] <= $maximum, 503);
        $stream = fopen($path, 'rb');
        abort_unless(is_resource($stream), 503);
        try {
            $open = fstat($stream);
            abort_unless($open && $open['ino'] === $stat['ino'] && $open['dev'] === $stat['dev'], 503);
            $bytes = stream_get_contents($stream, $maximum + 1);
            abort_unless(is_string($bytes) && strlen($bytes) === $stat['size'], 503);

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}
