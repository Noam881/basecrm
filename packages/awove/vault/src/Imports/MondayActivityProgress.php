<?php

namespace Awove\Vault\Imports;

use Awove\Core\Imports\Metadata;

/** Only metadata/receipt IDs survive. The OS lock is never a grant or an expiring takeover lease. */
final class MondayActivityProgress
{
    public array $state;

    private string $path;

    private ?array $owned = null;

    public function run(MondayActivityCatalog $catalog, \Closure $work): array
    {
        $hash = $catalog->hash();
        $directory = $catalog->directory();
        $lockPath = $directory.'/.activity-'.$hash.'.lock';
        $old = $this->stat($lockPath, false);
        $lock = fopen($lockPath, $old === null ? 'x+b' : 'r+b');
        abort_unless(is_resource($lock), 503);
        try {
            if ($old === null) {
                chmod($lockPath, 0600);
            }
            $opened = fstat($lock);
            $actual = $this->stat($lockPath);
            abort_unless($opened && $opened['ino'] === $actual['ino'] && $opened['dev'] === $actual['dev'], 503);
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409);
            $this->path = $directory.'/activity-progress-'.$hash.'.json';
            $this->owned = $this->stat($this->path, false);
            $this->state = $this->owned === null ? ['version' => 1, 'catalog' => $hash, 'events' => [], 'jobs' => []]
                : json_decode(file_get_contents($this->path, false, null, 0, 16777217), true, 32, JSON_THROW_ON_ERROR);
            $this->validate($catalog);

            return $work($this);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function save(MondayActivityCatalog $catalog): void
    {
        $this->validate($catalog);
        $bytes = json_encode($this->state, JSON_THROW_ON_ERROR);
        abort_unless(strlen($bytes) <= 16777216, 503);
        $current = $this->stat($this->path, false);
        abort_unless($current === $this->owned, 409);
        $temporary = dirname($this->path).'/.activity-progress-'.bin2hex(random_bytes(16));
        $stream = fopen($temporary, 'x+b');
        abort_unless(is_resource($stream), 503);
        $owner = fstat($stream);
        try {
            chmod($temporary, 0600);
            abort_unless(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream) && fsync($stream), 503);
            abort_unless($this->stat($this->path, false) === $this->owned && rename($temporary, $this->path), 503);
            $this->owned = $this->stat($this->path);
            abort_unless(hash_equals(hash('sha256', $bytes), hash_file('sha256', $this->path)), 503);
        } finally {
            fclose($stream);
            $remaining = @lstat($temporary);
            if ($remaining && $owner && $remaining['ino'] === $owner['ino'] && $remaining['dev'] === $owner['dev']) {
                unlink($temporary);
            }
        }
    }

    private function validate(MondayActivityCatalog $catalog): void
    {
        Metadata::exact($this->state, ['version', 'catalog', 'events', 'jobs']);
        abort_unless($this->state['version'] === 1 && $this->state['catalog'] === $catalog->hash()
            && is_array($this->state['events']) && is_array($this->state['jobs']) && count($this->state['events']) <= $catalog->data()['total'] && count($this->state['jobs']) <= 10000, 503);
        $keys = array_flip($catalog->keys());
        $m = $catalog->data();
        foreach ($this->state['events'] as $key => $e) {
            Metadata::exact($e, ['state', 'receipt_id', 'item_id', 'reason']);
            abort_unless(isset($keys[$key]) && in_array($e['state'], ['verified', 'blocked'], true), 503);
            if ($e['state'] === 'verified') {
                abort_unless(is_int($e['receipt_id']) && $e['receipt_id'] > 0 && $e['reason'] === null, 503);
                Metadata::uuid($e['item_id']);
            } else {
                abort_unless($e['receipt_id'] === null && $e['item_id'] === null && in_array($e['reason'], ['prohibited_data', 'oversize', 'source_changed', 'conflict'], true), 503);
            }
        }
        $running = 0;
        foreach ($this->state['jobs'] as $key => $job) {
            Metadata::uuid($key);
            Metadata::exact($job, ['actor_id', 'page', 'state', 'accepted', 'reason']);
            abort_unless(is_int($job['actor_id']) && $job['actor_id'] > 0 && is_int($job['page']) && isset($m['shards'][$job['page']])
                && in_array($job['state'], ['running', 'verified', 'review_required'], true) && is_int($job['accepted']) && $job['accepted'] >= 0 && $job['accepted'] <= 100
                && ($job['reason'] === null || in_array($job['reason'], ['prohibited_data', 'oversize', 'source_changed', 'conflict'], true)), 503);
            $running += $job['state'] === 'running' ? 1 : 0;
        }
        abort_unless($running <= 1, 503);
    }

    private function stat(string $path, bool $required = true): ?array
    {
        clearstatcache(true, $path);
        $s = @lstat($path);
        if ($s === false) {
            abort_if($required, 503);

            return null;
        }
        abort_unless(($s['mode'] & 0170000) === 0100000 && ($s['mode'] & 0077) === 0 && $s['uid'] === posix_geteuid() && $s['nlink'] === 1
            && realpath($path) === $path && $s['size'] <= 16777216, 503);

        return array_intersect_key($s, array_flip(['dev', 'ino', 'mode', 'nlink', 'uid', 'size', 'mtime', 'ctime']));
    }
}
