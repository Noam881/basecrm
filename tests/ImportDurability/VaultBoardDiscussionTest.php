<?php

use App\Integrations\Monday\AssetDownloader;
use App\Integrations\Monday\AssetLocation;
use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Lead;
use Awove\Core\Modules;
use Awove\Core\Services\Identities;
use Awove\Vault\Access;
use Awove\Vault\Enrollment;
use Awove\Vault\Files;
use Awove\Vault\Imports\Board\Assets;
use Awove\Vault\Imports\Board\CatalogPolicy;
use Awove\Vault\Imports\Board\Context;
use Awove\Vault\Imports\Board\Importer;
use Awove\Vault\Imports\Board\Notes;
use Awove\Vault\Imports\Board\Plan;
use Awove\Vault\Imports\Board\Policy;
use Awove\Vault\Imports\Board\Reviews;
use Awove\Vault\Imports\Board\Source;
use Awove\Vault\Imports\Board\Sources;
use Awove\Vault\Imports\ImportWindow;
use Awove\Vault\Imports\MondaySource;
use Awove\Vault\Imports\MondaySourceFailure;
use Awove\Vault\Models\Attachment;
use Awove\Vault\Models\BoardAssetTransfer;
use Awove\Vault\Models\Item;
use Awove\Vault\Models\UnlockGrant;
use Awove\Vault\Notifications\EmailChallenge;
use Awove\Vault\Riddle;
use Awove\Vault\Rotation;
use Awove\Vault\Unlocks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')->and(DB::transactionLevel())->toBe(0);
    expect(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Http::preventStrayRequests();
    Notification::fake();
    $this->withoutVite();
    $this->boardDir = realpath(sys_get_temp_dir()).'/fictional-vault-board-'.Str::uuid();
    mkdir($this->boardDir, 0700);
    $manifest = $this->boardDir.'/manifest.json';
    file_put_contents($manifest, json_encode(['id' => 'fictional-board', 'modules' => ['vault']]));
    config(['app.debug' => false, 'core.manifest' => $manifest, 'core.installation' => 'fictional-board', 'vault.auth_mode' => 'email_riddle',
        'vault.key_file' => null, 'vault.active_key' => 'fictional-board', 'vault.keys' => ['fictional-board' => base64_encode(random_bytes(32))],
        'hashing.argon.memory' => 1024, 'hashing.argon.time' => 1, 'hashing.argon.threads' => 1, 'mail.default' => 'array', 'mail.mailers.array.transport' => 'array']);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
});

afterEach(function () {
    $this->travelBack();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    (new Filesystem)->deleteDirectory($this->boardDir);
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

function vbdMap(array $f, array $source, int $company): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source,
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', json_encode($source)), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key,
        ['state' => 'verified', 'target_type' => 'core.company', 'target_id' => (string) $company, 'result_fingerprint' => hash('sha256', 'fictional-context-'.$company)]);

    return $r['mapping_id'];
}

function vbdFixture(string $directory, bool $register = true, bool $upload = true): array
{
    $user = User::factory()->create(['active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Administrator');
    $user->givePermissionTo([...app(Modules::class)->installed()['vault']->permissions(), 'imports.manage', 'identities.manage', 'identities.view.all']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Fictional office']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'monday', 'source_account' => '8800',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'ledger', 'boundary', 'batch');
    $identity = vbdMap($f, ['board_id' => 'account', 'entity_type' => 'account', 'entity_id' => '8800', 'target_role' => 'internal-company', 'relation_key' => 'primary'], $company->id);
    $board = vbdMap($f, ['board_id' => '2200', 'entity_type' => 'board', 'entity_id' => '2200', 'target_role' => 'internal-board-context', 'relation_key' => 'primary'], $company->id);
    $metadata = ['id' => '3001', 'item_id' => null, 'creator_id' => '-4', 'created_at' => '2025-01-02', 'updated_at' => null,
        'assets' => [], 'replies' => [['id' => '3002', 'creator_id' => null, 'created_at' => null, 'updated_at' => null, 'assets' => [['id' => '4001']]]]];
    $thread = ['request_key' => (string) Str::uuid(), 'metadata' => $metadata, 'assets' => [['asset_id' => '4001', 'reply_id' => '3002', 'source_index' => 0, 'request_key' => (string) Str::uuid()]]];
    $data = ['version' => 1, 'approved' => true, 'installation_id' => 'fictional-board', 'boundary' => $boundary, 'provider' => 'monday', 'account_id' => '8800',
        'api_version' => '2026-10', 'code_revision' => str_repeat('b', 40), 'mapping_revision' => str_repeat('a', 64), 'plan_revision' => str_repeat('c', 64),
        'batch_key' => $batch['id'], 'identity_mapping_id' => $identity, 'board_mapping_id' => $board, 'company_id' => $company->id, 'board_id' => '2200', 'threads' => [$thread]];
    $path = $directory.'/plan.json';
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
    chmod($path, 0600);
    config(['vault.monday_board_plan_file' => $path, 'vault.monday_board_plan_sha256' => hash_file('sha256', $path)]);
    $policy = new class implements Policy
    {
        public ?Closure $afterOriginal = null;

        public ?Closure $afterAuthorization = null;

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source): void
        {
            app(CatalogPolicy::class)->authorize($actor, $batch, $identity, $board, $source);
            if ($this->afterAuthorization) {
                ($this->afterAuthorization)();
            }
        }

        public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, DocumentSource $source, array $original): void
        {
            app(CatalogPolicy::class)->authorizeOriginal($actor, $batch, $identity, $board, $source, $original);
            if ($this->afterOriginal) {
                ($this->afterOriginal)();
            }
        }
    };
    if ($register) {
        app(Sources::class)->register('monday', Plan::ROLE, $policy);
    }
    $answer = 'Fictional shared phrase';
    app(Riddle::class)->configure(Enrollment::installation(), 'Fictional question?', $answer, $answer);
    app(Riddle::class)->approve(Enrollment::installation(), $user);
    if (! $upload) {
        // Approval grants no action permission; issue a genuine new grant with this reduced ACL.
        $user->revokePermissionTo('vault.files.upload');
    }
    $request = Request::create('/vault/api/imports/monday/boards/threads/next', 'POST');
    $store = new Store('fictional-board', new ArraySessionHandler(120), Str::random(40));
    $store->start();
    $request->setLaravelSession($store);
    $request->setUserResolver(fn () => $user);
    $challenge = app(Unlocks::class)->emailStart($request);
    $notification = Notification::sent($user, EmailChallenge::class)->last();
    parse_str(parse_url($notification->url, PHP_URL_FRAGMENT), $fragment);
    app(Unlocks::class)->email($request, ['challenge_id' => $challenge['challenge_id'], 'token' => $fragment['token']]);
    app(Unlocks::class)->factor($request, ['challenge_id' => $challenge['challenge_id'], 'answer' => $answer]);
    $original = ['board_id' => '2200', 'post' => [...$metadata, 'body' => '<b>FICTIONAL-BOARD-ORIGINAL</b>', 'creator_name' => null,
        'replies' => [[...$metadata['replies'][0], 'parent_id' => '3001', 'body' => 'Fictional reply', 'creator_name' => null]]]];

    $original = json_decode(SourceActivityEnvelope::json($original), true, 64, JSON_THROW_ON_ERROR);

    return [...$f, ...compact('identity', 'board', 'thread', 'policy', 'request', 'original'), 'plan' => Plan::load()];
}

function vbdPreserve(array $f, ?array $original = null, ?string $key = null): array
{
    return app(Notes::class)->preserve($f['request'], $f['boundary'], $f['batch']['id'], $f['identity'], $key ?? $f['thread']['request_key'], $f['plan']->source($f['thread'])->data, $original ?? $f['original']);
}

function vbdRead(array $f): array
{
    return app(Notes::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity'], $f['plan']->source($f['thread'])->data);
}

function vbdHttpUnlock($test, array $f): array
{
    $test->actingAs($f['user'])->withSession(['board_history_fixture' => true]);
    $test->withCredentials()->withCookie(config('session.cookie'), app('session.store')->getId());
    $start = $test->postJson('/vault/api/auth/email-start', [])->assertOk()->json();
    $notice = Notification::sent($f['user'], EmailChallenge::class)->last();
    parse_str(parse_url($notice->url, PHP_URL_FRAGMENT), $fragment);
    $test->postJson('/vault/api/auth/email', ['challenge_id' => $start['challenge_id'], 'token' => $fragment['token']])->assertOk();

    return $test->postJson('/vault/api/auth/factor', ['challenge_id' => $start['challenge_id'], 'answer' => 'Fictional shared phrase'])->assertOk()->json();
}

it('returns empty board history over HTTP before the approved plan has an import batch without locking the genuine grant', function () {
    $f = vbdFixture($this->boardDir);
    $data = $f['plan']->data;
    $data['batch_key'] = (string) Str::uuid();
    $path = config('vault.monday_board_plan_file');
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
    config(['vault.monday_board_plan_sha256' => hash_file('sha256', $path)]);
    expect(Batch::whereKey($data['batch_key'])->exists())->toBeFalse();
    $grant = vbdHttpUnlock($this, $f);
    $counts = [Batch::count(), Mapping::count(), Operation::count(), Item::count(), Attachment::count()];

    $this->getJson('/vault/api/board-history')->assertOk()->assertExactJson(['entries' => [], 'next_after' => null])
        ->assertHeader('X-BaseCRM-Vault-API', 'failure-diagnostics-v1');
    expect([Batch::count(), Mapping::count(), Operation::count(), Item::count(), Attachment::count()])->toBe($counts)
        ->and(Batch::whereKey($data['batch_key'])->exists())->toBeFalse();
    $this->getJson('/vault/api/auth/status')->assertOk()->assertJsonPath('unlocked', true)
        ->assertJsonPath('issued_at', $grant['issued_at'])->assertJsonPath('expires_at', $grant['expires_at']);
    Http::assertNothingSent();

    $this->postJson('/vault/api/board-history/999999/entry', [])->assertNotFound();
    $this->travel(301)->seconds();
    $this->getJson('/vault/api/board-history')->assertStatus(423);
});

it('keeps an unimported board history empty while preserving permission and plan integrity failures', function () {
    $f = vbdFixture($this->boardDir);
    vbdHttpUnlock($this, $f);
    $this->getJson('/vault/api/board-history')->assertOk()->assertExactJson(['entries' => [], 'next_after' => null]);
    $path = config('vault.monday_board_plan_file');
    $bytes = file_get_contents($path);
    file_put_contents($path, $bytes.' ');
    $this->getJson('/vault/api/board-history')->assertStatus(503);
    file_put_contents($path, $bytes);
    Mapping::whereKey($f['board'])->update(['target_id' => (string) ($f['company']->id + 1)]);
    $this->getJson('/vault/api/board-history')->assertStatus(409);
    Mapping::whereKey($f['board'])->update(['target_id' => (string) $f['company']->id]);
    $f['user']->revokePermissionTo('imports.manage');
    // Permission changes invalidate the old grant before the context is read.
    $this->getJson('/vault/api/board-history')->assertStatus(423);
    $f['user']->roles()->where('name', 'Administrator')->firstOrFail()->revokePermissionTo('imports.manage');
    expect($f['user']->fresh()->can('imports.manage'))->toBeFalse();
    vbdHttpUnlock($this, $f);
    $this->getJson('/vault/api/board-history')->assertForbidden();
});

it('does not conceal a missing accepted board-history item as an empty pre-import history', function () {
    $f = vbdFixture($this->boardDir);
    $saved = vbdPreserve($f);
    expect($saved['state'])->toBe('verified');
    vbdHttpUnlock($this, $f);
    $this->getJson('/vault/api/board-history')->assertOk()->assertJsonCount(1, 'entries');
    DB::table('vault_items')->where('id', $saved['item_id'])->delete();
    $this->getJson('/vault/api/board-history')->assertNotFound();
});

function vbdTransport(array $f, ?Closure $alter = null): Source
{
    $transport = new class($f, $alter) extends MondaySource
    {
        public int $calls = 0;

        public function __construct(private array $f, private ?Closure $alter) {}

        public function query(Request $request, string $query, array $variables): array
        {
            ImportWindow::require($request);
            $this->calls++;
            $base = ['me' => ['account' => ['id' => '8800']], 'version' => ['value' => '2026-10']];
            if (str_contains($query, 'BaseCrmVaultBoardMetadata')) {
                expect($query)->toContain('state:all', 'board_updates_only:true');
                $data = $base + ['boards' => [['id' => '2200', 'updates' => [$this->f['thread']['metadata']]]]];
            } elseif (str_contains($query, 'BaseCrmVaultBoardOriginal')) {
                expect($variables)->toBe(['posts' => ['3001']]);
                $post = $this->f['original']['post'];
                unset($post['creator_name']);
                foreach ($post['replies'] as &$reply) {
                    unset($reply['creator_name'], $reply['parent_id']);
                } unset($reply);
                $data = $base + ['updates' => [$post]];
            } else {
                expect($variables)->toBe(['ids' => ['4001']]);
                $data = $base + ['assets' => [['id' => '4001', 'name' => 'fictional.png', 'file_extension' => '.PNG', 'file_size' => strlen(vbdPng()), 'created_at' => '2025-01-03', 'public_url' => 'https://files.monday.com/fictional']]];
            }

            return $this->alter ? ($this->alter)($data, $this->calls, $query) : $data;
        }
    };
    $downloader = new class extends AssetDownloader
    {
        public function download(AssetLocation $asset, int $maximumBytes): string
        {
            expect($asset->id())->toBe('4001')->and($asset->extension())->toBe('png')->and($asset->size())->toBe(strlen(vbdPng()))->and($maximumBytes)->toBe(Files::MAX_BYTES);

            return vbdPng();
        }
    };
    $source = new Source($transport, $downloader);
    app()->instance(Source::class, $source);

    return $source;
}

function vbdPng(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
}

it('retains the whole genuine thread encrypted once without Item activities or ordinary Vault access', function () {
    $f = vbdFixture($this->boardDir);
    $counts = [Lead::count(), Activity::count()];
    $grant = UnlockGrant::sole()->getAttributes();
    $a = vbdPreserve($f);
    $b = vbdPreserve($f);
    $c = vbdPreserve($f, key: (string) Str::uuid());
    $item = Item::findOrFail($a['item_id']);
    expect($a['state'])->toBe('verified')->and($a['item_id'])->toBe($b['item_id'], $c['item_id'])->and(Item::count())->toBe(1)
        ->and(vbdRead($f)['originals'])->toBe($f['original'])->and($item->encrypted_payload)->not->toContain('FICTIONAL-BOARD-ORIGINAL')
        ->and([Lead::count(), Activity::count()])->toBe($counts)->and(UnlockGrant::sole()->getAttributes())->toBe($grant)
        ->and(Access::items($f['user'])->count())->toBe(0)->and(Access::allowed($f['user'], 'update', $item))->toBeFalse()
        ->and(Access::allowed($f['user'], 'files.upload', $item))->toBeFalse();
    expect(app(Reviews::class)->listing($f['request'])['entries'][0])->toMatchArray(['board_id' => '2200', 'post_id' => '3001', 'reply_count' => 1, 'asset_count' => 1]);
});

it('keeps default custody denied and rejects Item or reply parent substitution before claiming', function () {
    $f = vbdFixture($this->boardDir, false);
    expect(fn () => vbdPreserve($f))->toThrow(HttpException::class);
    app(Sources::class)->register('monday', Plan::ROLE, $f['policy']);
    $bad = $f['original'];
    $bad['post']['item_id'] = 'fake-item';
    expect(fn () => vbdPreserve($f, $bad))->toThrow(HttpException::class);
    $bad = $f['original'];
    $bad['post']['replies'][0]['parent_id'] = 'wrong-post';
    expect(fn () => vbdPreserve($f, $bad))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'board-post')->count())->toBe(0);
});

it('compares two complete raw body passes and real Board membership before preserving', function () {
    $f = vbdFixture($this->boardDir);
    $source = vbdTransport($f);
    $authorize = fn () => app(Context::class)->require($f['request'], $f['boundary'], $f['batch']['id'], $f['identity'], $f['plan']->source($f['thread']));
    expect(SourceActivityEnvelope::json($source->thread($f['request'], $f['plan'], $f['thread'], $authorize)))->toBe(SourceActivityEnvelope::json($f['original']));
    $source = vbdTransport($f, function ($data, $call) {
        if ($call === 3) {
            $data['updates'][0]['replies'][0]['body'] = 'changed';
        }

        return $data;
    });
    expect(fn () => $source->thread($f['request'], $f['plan'], $f['thread'], $authorize))->toThrow(MondaySourceFailure::class);
    expect(Item::count())->toBe(0);
});

it('rolls back claim and Note if the original grant expires during policy authorization', function () {
    $f = vbdFixture($this->boardDir);
    $expiry = UnlockGrant::sole()->expires_at;
    $f['policy']->afterOriginal = fn () => $this->travelTo($expiry);
    expect(fn () => vbdPreserve($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Operation::whereIn('mapping_id', Mapping::select('id')->where('entity_type', 'board-post'))->count())->toBe(0);
});

it('preserves a reply image through the native encrypted hook and replays without another download', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    vbdTransport($f);
    $before = [Lead::count(), Activity::count()];
    $grant = UnlockGrant::sole()->getAttributes();
    $a = app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]);
    $b = app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]);
    $row = BoardAssetTransfer::sole();
    $file = Attachment::sole();
    $read = app(Files::class)->inspectStored($f['request'], $file, $row);
    expect($a)->toBe(['state' => 'verified', 'replayed' => false])->and($b)->toBe(['state' => 'verified', 'replayed' => true])
        ->and($row->state)->toBe('committed')->and($file->id)->toBe($row->file_id, $row->attachment_id)
        ->and($read['plaintext'])->toBe(vbdPng())->and($read['metadata']['source']['file_extension'])->toBe('.PNG')
        ->and($read['metadata']['source']['creator_id'])->toBeNull()->and($read['metadata']['source']['reply_id'])->toBe('3002')
        ->and(Storage::disk('local')->get($file->private_path))->not->toContain(vbdPng())
        ->and(vbdRead($f)['originals'])->toBe($f['original'])->and(Item::sole()->version)->toBe(2)
        ->and([Lead::count(), Activity::count()])->toBe($before)->and(UnlockGrant::sole()->getAttributes())->toBe($grant);
    $response = app(Assets::class)->download($f['request'], $row->thread_mapping_id, $row->id);
    ob_start();
    $response->sendContent();
    $bytes = ob_get_clean();
    expect($bytes)->toBe(vbdPng());
});

it('refuses late canonical conflict or permission loss before exporting any thread bytes', function (bool $permission) {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    $map = Mapping::where('entity_type', 'board-post')->sole();
    $response = app(Reviews::class)->export($f['request'], $map->id);
    if ($permission) {
        $f['user']->revokePermissionTo('imports.manage');
    } else {
        DB::table('crm_import_mappings')->where('id', $map->id)->update(['state' => 'conflict']);
    }
    ob_start();
    try {
        $response->sendContent();
        $refused = false;
    } catch (StreamedResponseException $caught) {
        $inner = $caught->getInnerException();
        $refused = $inner instanceof HttpExceptionInterface
            || $inner instanceof AuthorizationException
            || $inner instanceof ModelNotFoundException;
    }
    $bytes = ob_get_clean();
    expect($refused)->toBeTrue()->and($bytes)->toBe('');
})->with([false, true]);

it('does not silently accept an unexplained native file or version mutation', function () {
    $f = vbdFixture($this->boardDir);
    $r = vbdPreserve($f);
    DB::table('vault_items')->where('id', $r['item_id'])->update(['version' => 2]);
    expect(fn () => vbdRead($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(1)->and(BoardAssetTransfer::count())->toBe(0);
});

it('retains a durable reservation and owned ciphertext after rollback without adopting or retrying it', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    vbdTransport($f);
    Attachment::creating(fn () => throw new RuntimeException('Fictional interrupted native attachment'));
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toThrow(RuntimeException::class);
    $row = BoardAssetTransfer::sole();
    expect($row->state)->toBe('reserved')->and(Attachment::count())->toBe(0)->and(Item::sole()->version)->toBe(1)
        ->and(Storage::disk('local')->exists($row->private_path))->toBeTrue()
        ->and(Storage::disk('local')->get($row->private_path))->not->toContain(vbdPng());
    expect(app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toBe(['state' => 'reconciliation-required', 'replayed' => false]);
    $cleanup = clone $f['request'];
    $cleanup->headers->set('Content-Type', 'application/json');
    $cleanup->setJson(new InputBag(['cleanup' => true]));
    expect(app(Assets::class)->reconcile($cleanup, $row->id))->toBe(['state' => 'cleaned', 'can_cleanup' => false, 'ledger_quarantine_retained' => true])
        ->and(Storage::disk('local')->exists($row->private_path))->toBeFalse()->and(Operation::findOrFail($row->operation_id)->state)->toBe('failed')
        ->and(vbdRead($f)['originals'])->toBe($f['original']);
});

it('refuses a root-versus-reply asset substitution before creating a transfer or downloading', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    $asset = $f['thread']['assets'][0];
    $asset['reply_id'] = null;
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $asset))->toThrow(HttpException::class);
    expect(BoardAssetTransfer::count())->toBe(0)->and(Attachment::count())->toBe(0);
});

it('rechecks the original grant after source metadata and refuses before downloading at exact expiry', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    $expiry = UnlockGrant::sole()->expires_at;
    vbdTransport($f, function ($data, $call) use ($expiry) {
        if ($call === 2) {
            $this->travelTo($expiry);
        }

        return $data;
    });
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toThrow(HttpException::class);
    expect(BoardAssetTransfer::sole()->state)->toBe('pending')->and(Attachment::count())->toBe(0)->and(Item::sole()->version)->toBe(1);
});

it('rechecks file permission at deferred image output and emits no bytes after revocation', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    vbdTransport($f);
    app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]);
    $row = BoardAssetTransfer::sole();
    $response = app(Assets::class)->download($f['request'], $row->thread_mapping_id, $row->id);
    $f['user']->revokePermissionTo('vault.files.download');
    ob_start();
    try {
        $response->sendContent();
        $refused = false;
    } catch (StreamedResponseException $caught) {
        $inner = $caught->getInnerException();
        $refused = $inner instanceof HttpExceptionInterface
            || $inner instanceof AuthorizationException
            || $inner instanceof ModelNotFoundException;
    }
    $bytes = ob_get_clean();
    expect($refused)->toBeTrue()->and($bytes)->toBe('')->and(Attachment::count())->toBe(1);
});

it('pins source selections to the immutable plan before any transport call', function () {
    $f = vbdFixture($this->boardDir);
    $calls = 0;
    $source = vbdTransport($f, function ($data) use (&$calls) {
        $calls++;

        return $data;
    });
    $bad = $f['thread'];
    $bad['metadata']['id'] = 'unselected-post';
    expect(fn () => $source->thread($f['request'], $f['plan'], $bad, fn () => null))->toThrow(HttpException::class);
    $badAsset = $f['thread']['assets'][0];
    $badAsset['asset_id'] = 'unselected-asset';
    expect(fn () => $source->asset($f['request'], $f['plan'], $f['thread'], $badAsset, fn () => null))->toThrow(HttpException::class);
    expect($calls)->toBe(0)->and(Item::count())->toBe(0);
});

it('keeps canonical thread and attachment evidence valid through native encryption-key rotation', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    vbdTransport($f);
    app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]);
    $row = BoardAssetTransfer::sole();
    $receipt = Operation::findOrFail($row->operation_id)->getAttributes();
    config(['vault.keys' => [...config('vault.keys'), 'fictional-next' => base64_encode(random_bytes(32))], 'vault.active_key' => 'fictional-next']);
    $rotated = app(Rotation::class)->run(true);
    expect($rotated['files'])->toBe(1)->and(Operation::findOrFail($row->operation_id)->getAttributes())->toBe($receipt)
        ->and(vbdRead($f)['originals'])->toBe($f['original'])
        ->and(app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toBe(['state' => 'verified', 'replayed' => true]);
});

it('imports the server-selected thread once and reconciles the final request without another source read', function () {
    $f = vbdFixture($this->boardDir);
    $calls = 0;
    vbdTransport($f, function ($data) use (&$calls) {
        $calls++;

        return $data;
    });
    $request = clone $f['request'];
    $request->headers->set('Content-Type', 'application/json');
    $request->setJson(new InputBag(['request_key' => $f['thread']['request_key']]));
    $first = app(Importer::class)->nextThread($request);
    $second = app(Importer::class)->nextThread($request);
    expect($first)->toMatchArray(['state' => 'verified', 'replayed' => false, 'threads_accepted' => 1, 'pending_thread_request_key' => null])
        ->and($second)->toMatchArray(['state' => 'verified', 'replayed' => true, 'threads_accepted' => 1, 'pending_thread_request_key' => null])
        ->and($calls)->toBe(4)->and(Item::count())->toBe(1)->and(Mapping::where('entity_type', 'board-post')->count())->toBe(1);
});

it('requires upload permission before a pending asset journal or any source fetch', function () {
    $f = vbdFixture($this->boardDir, upload: false);
    vbdPreserve($f);
    $calls = 0;
    vbdTransport($f, function ($data) use (&$calls) {
        $calls++;

        return $data;
    });
    expect(Access::has($f['user'], 'files.upload'))->toBeFalse();
    $grant = UnlockGrant::sole()->getAttributes();
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toThrow(HttpException::class);
    expect(BoardAssetTransfer::count())->toBe(0)->and(Attachment::count())->toBe(0)->and($calls)->toBe(0)
        ->and(UnlockGrant::sole()->getAttributes())->toBe($grant);
});

it('freshly requires upload permission after each source hop and invalidates a changed Vault fingerprint', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    $permission = Permission::findByName('vault.files.upload');
    $calls = 0;
    vbdTransport($f, function ($data) use (&$calls, $permission, $f) {
        $calls++;
        DB::table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $f['user']->id)->delete();

        return $data;
    });
    $grant = UnlockGrant::sole()->getAttributes();
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toThrow(HttpException::class);
    expect($calls)->toBe(1)->and(BoardAssetTransfer::sole()->state)->toBe('pending')->and(Attachment::count())->toBe(0)
        ->and(UnlockGrant::count())->toBe(0);
});

it('rechecks upload permission after retained-thread policies before the pending intent commits', function () {
    $f = vbdFixture($this->boardDir);
    vbdPreserve($f);
    $permission = Permission::findByName('vault.files.upload');
    $f['policy']->afterOriginal = fn () => DB::table('model_has_permissions')->where('permission_id', $permission->id)->where('model_id', $f['user']->id)->delete();
    $calls = 0;
    vbdTransport($f, function ($data) use (&$calls) {
        $calls++;

        return $data;
    });
    $grant = UnlockGrant::sole()->getAttributes();
    expect(fn () => app(Assets::class)->retain($f['request'], $f['plan'], $f['thread'], $f['thread']['assets'][0]))->toThrow(HttpException::class);
    expect(BoardAssetTransfer::count())->toBe(0)->and(Attachment::count())->toBe(0)->and($calls)->toBe(0)
        ->and(UnlockGrant::sole()->getAttributes())->toBe($grant);
});
