<?php

use Awove\Core\Imports\Runtime;
use Awove\Vault\Imports\MondayActivityCatalog;
use Awove\Vault\Imports\MondayActivityProgress;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')
        ->and(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    Http::preventStrayRequests();
    $this->capacityDirectory = realpath(sys_get_temp_dir()).'/fictional-catalog-capacity-'.bin2hex(random_bytes(12));
    mkdir($this->capacityDirectory, 0700);
    $installation = $this->capacityDirectory.'/installation.json';
    file_put_contents($installation, json_encode(['id' => 'fictional-capacity', 'modules' => ['vault']], JSON_THROW_ON_ERROR));
    chmod($installation, 0600);
    config(['core.installation' => 'fictional-capacity', 'core.manifest' => $installation]);
});

afterEach(function () {
    DB::disableQueryLog();
    if (isset($this->capacityDirectory)) {
        (new Filesystem)->deleteDirectory($this->capacityDirectory);
    }
    Http::assertNothingSent();
});

function capacityUuid(int $number): string
{
    return sprintf('a0000000-0000-4000-8000-%012x', $number);
}

/** Metadata only: constructing a catalog does not claim that its Source pages have been retained. */
function capacityCatalog($test, int $count): array
{
    $shards = [];
    for ($offset = 0; $offset < $count; $offset += 100) {
        $keys = $requests = [];
        for ($i = $offset; $i < min($offset + 100, $count); $i++) {
            $keys[] = MondayActivityCatalog::key('4400', 'fictional-event-'.$i);
            $requests[] = capacityUuid($i);
        }
        $shards[] = ['file' => sprintf('activity-%016x.json', $offset), 'sha256' => str_repeat('a', 64),
            'board_id' => '4400', 'item_id' => '5500', 'from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-01T00:00:00Z',
            'page' => intdiv($offset, 100) + 1, 'limit' => 100, 'board_mapping_id' => 1, 'event_keys' => $keys, 'request_keys' => $requests];
    }
    $manifest = ['version' => 1, 'approved' => true, 'installation_id' => 'fictional-capacity', 'boundary' => Runtime::current()['boundary'],
        'provider' => 'monday', 'account_id' => '6600', 'api_version' => '2026-10', 'code_revision' => str_repeat('b', 40),
        'mapping_revision' => str_repeat('c', 64), 'plan_revision' => str_repeat('d', 64), 'batch_key' => capacityUuid(999999),
        'identity_mapping_id' => 1, 'total' => $count, 'shards' => $shards];
    $path = $test->capacityDirectory.'/catalog.json';
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
    chmod($path, 0600);
    config(['vault.monday_activity_catalog_file' => $path, 'vault.monday_activity_catalog_sha256' => hash_file('sha256', $path)]);

    return [$manifest, $path, new MondayActivityCatalog];
}

it('retains and reloads a full capacity metadata frontier above the former byte limits', function () {
    [$manifest, $path, $catalog] = capacityCatalog($this, 50000);
    expect(filesize($path))->toBeGreaterThan(4194304)->toBeLessThan(8388608)
        ->and($catalog->data()['total'])->toBe(50000)->and($catalog->keys())->toHaveCount(50000);
    $progress = new MondayActivityProgress;
    $progress->run($catalog, function ($progress) use ($catalog): array {
        foreach ($catalog->keys() as $i => $key) {
            $progress->state['events'][$key] = ['state' => 'verified', 'receipt_id' => PHP_INT_MAX - $i, 'item_id' => capacityUuid($i), 'reason' => null];
        }
        for ($i = 0; $i < 10000; $i++) {
            $progress->state['jobs'][capacityUuid(100000 + $i)] = ['actor_id' => PHP_INT_MAX, 'page' => $i % 500, 'state' => 'verified', 'accepted' => 100, 'reason' => null];
        }
        $progress->save($catalog);

        return [];
    });
    $frontier = $this->capacityDirectory.'/activity-progress-'.$catalog->hash().'.json';
    expect(filesize($frontier))->toBeGreaterThan(8388608)->toBeLessThan(16777216);
    unset($manifest, $progress);
    expect((new MondayActivityProgress)->run($catalog, fn ($progress) => [count($progress->state['events']), count($progress->state['jobs'])]))->toBe([50000, 10000]);
});

it('refuses catalogs beyond the event or header bound', function (string $bound) {
    [, $path, $catalog] = capacityCatalog($this, $bound === 'events' ? 50001 : 1);
    if ($bound === 'header') {
        $bytes = file_get_contents($path);
        file_put_contents($path, $bytes.str_repeat(' ', 8388609 - strlen($bytes)));
        config(['vault.monday_activity_catalog_sha256' => hash_file('sha256', $path)]);
    }
    expect(fn () => $catalog->data())->toThrow(HttpException::class);
})->with(['events', 'header']);

it('refuses a frontier beyond its byte bound before parsing it', function () {
    [, , $catalog] = capacityCatalog($this, 1);
    $path = $this->capacityDirectory.'/activity-progress-'.$catalog->hash().'.json';
    file_put_contents($path, str_repeat(' ', 16777217));
    chmod($path, 0600);
    expect(fn () => (new MondayActivityProgress)->run($catalog, fn () => []))->toThrow(HttpException::class);
});

it('looks up a bounded chunk with constant runtime queries and explicit missing keys', function () {
    [$manifest, , $catalog] = capacityCatalog($this, 500);
    $catalog->data();
    $keys = array_merge(...array_column($manifest['shards'], 'event_keys'));
    $missing = hash('sha256', 'fictional-absent-event');
    $keys[499] = $missing;
    DB::enableQueryLog();
    DB::flushQueryLog();
    $found = $catalog->locators($keys);
    $runtime = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'current_database()'));
    expect($found)->toHaveCount(500)->and($found[$keys[0]])->toBe(['page' => 0, 'request_key' => capacityUuid(0)])
        ->and($found[$keys[498]])->toBe(['page' => 4, 'request_key' => capacityUuid(498)])->and($found[$missing])->toBeNull()
        ->and($runtime)->toHaveCount(2);
    expect(fn () => $catalog->locators([...$keys, $missing]))->toThrow(HttpException::class);
});

it('refuses drift before a bulk lookup result can escape', function (string $change) {
    [$manifest, $path, $catalog] = capacityCatalog($this, 2);
    $catalog->data();
    $changed = false;
    DB::listen(function (QueryExecuted $query) use ($change, $path, &$changed): void {
        if ($changed || ! str_contains($query->sql, 'current_database()')) {
            return;
        }
        $changed = true;
        if ($change === 'configuration') {
            config(['vault.monday_activity_catalog_sha256' => str_repeat('0', 64)]);
        } elseif ($change === 'file') {
            file_put_contents($path, ' ', FILE_APPEND);
        } else {
            config(['app.url' => 'https://changed.example.test']);
        }
    });
    try {
        $catalog->locators($manifest['shards'][0]['event_keys']);
        test()->fail('Changed catalog context was accepted.');
    } catch (HttpException $error) {
        expect($changed)->toBeTrue()->and($error->getStatusCode())->toBe(409);
    }
})->with(['configuration', 'file', 'boundary']);
