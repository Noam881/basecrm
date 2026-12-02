<?php

use App\Integrations\Monday\ReadOnlyClient;
use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Lead;
use Awove\Core\Modules;
use Awove\Core\Services\Identities;
use Awove\Core\Services\Leads;
use Awove\Vault\Access;
use Awove\Vault\Enrollment;
use Awove\Vault\Http\SourceEventReviewController;
use Awove\Vault\Imports\ImportWindow;
use Awove\Vault\Imports\MondayActivityCatalog;
use Awove\Vault\Imports\MondayActivityImport;
use Awove\Vault\Imports\MondayActivityRegistration;
use Awove\Vault\Imports\MondaySourceFailure;
use Awove\Vault\Imports\MondayToken;
use Awove\Vault\Imports\SourceEventPolicy;
use Awove\Vault\Imports\SourceEventReviewResolver;
use Awove\Vault\Imports\SourceEventReviews;
use Awove\Vault\Imports\SourceEvents;
use Awove\Vault\Imports\SourceEventSources;
use Awove\Vault\Models\Item;
use Awove\Vault\Models\UnlockGrant;
use Awove\Vault\Notifications\EmailChallenge;
use Awove\Vault\Records;
use Awove\Vault\Riddle;
use Awove\Vault\Rotation;
use Awove\Vault\Unlocks;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')->and(DB::transactionLevel())->toBe(0);
    expect(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Http::preventStrayRequests();
    Notification::fake();
    $this->withoutVite();
    $this->vsaManifest = tempnam(sys_get_temp_dir(), 'fictional-vault-activity-');
    file_put_contents($this->vsaManifest, json_encode(['id' => 'fictional-source-activity', 'modules' => ['vault']]));
    config(['core.manifest' => $this->vsaManifest, 'core.installation' => 'fictional-source-activity', 'app.debug' => false, 'vault.auth_mode' => 'email_riddle',
        'vault.key_file' => null, 'vault.active_key' => 'fictional-events', 'vault.keys' => ['fictional-events' => base64_encode(random_bytes(32))],
        'hashing.argon.memory' => 1024, 'hashing.argon.time' => 1, 'hashing.argon.threads' => 1, 'mail.default' => 'array', 'mail.mailers.array.transport' => 'array']);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
});

afterEach(function () {
    $this->travelBack();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    @unlink($this->vsaManifest);
    foreach ($this->activityDirectories ?? [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

function vsaMap(array $f, array $source, string $type, int $id): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source,
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', json_encode($source)), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key,
        ['state' => 'verified', 'target_type' => $type, 'target_id' => (string) $id, 'result_fingerprint' => hash('sha256', 'fictional-context-'.$id)]);

    return $r['mapping_id'];
}

function vsaFixture(bool $register = true, string $provider = 'fixture-vault-event'): array
{
    $user = User::factory()->create(['name' => 'Yael Cohen', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Administrator');
    $user->givePermissionTo([...app(Modules::class)->installed()['vault']->permissions(), 'imports.manage', 'identities.manage', 'identities.view.all', 'leads.view.all', 'leads.edit.all']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Rimon Office']);
    $contact = app(Identities::class)->create($user, 'contacts', ['name' => 'Noa Levi', 'company_id' => $company->id]);
    $lead = app(Leads::class)->create($user, ['title' => 'Fictional enquiry', 'contact_id' => $contact->id, 'company_id' => $company->id,
        'owner_id' => $user->id, 'status_id' => 'new', 'priority' => 'normal', 'source' => 'Unknown']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => $provider, 'source_account' => '8800',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'contact', 'lead', 'ledger', 'boundary', 'batch');
    $f['identity_map'] = vsaMap($f, ['board_id' => 'account', 'entity_type' => 'account', 'entity_id' => '8800', 'target_role' => 'internal-company', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['board_map'] = vsaMap($f, ['board_id' => '2200', 'entity_type' => 'board', 'entity_id' => '2200', 'target_role' => 'internal-board-context', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['member_map'] = vsaMap($f, ['board_id' => '2200', 'entity_type' => 'item', 'entity_id' => '2001', 'target_role' => 'primary-lead', 'relation_key' => 'primary'], 'core.lead', $lead->id);
    $metadata = ['id' => 'event-fixture', 'event' => 'change_column_value', 'entity' => 'pulse', 'user_id' => '-4', 'created_at' => '17642670111234567', 'account_id' => '8800'];
    $f['payload'] = ['metadata' => $metadata, 'data' => "  FICTIONAL-SECRET-EVENT\0 \n{\"amount\":12345678901234567890.1234500,\"escape\":\"\\u05d0\"}  "];
    $f['context'] = ['role' => 'vault-review', 'revision' => 1, 'whole_owner' => 'vault', 'review_flags' => ['source_activity_review_required'], 'metadata' => $metadata,
        'evidence' => ['provider_matches' => [['board_id' => '2200', 'item_id' => '2001', 'mapping_id' => $f['member_map'],
            'evidence' => [['report_sha256' => str_repeat('d', 64), 'selector_index' => 0, 'page' => 1]]]], 'interpreted_references' => []]];
    $f['key'] = (string) Str::uuid();
    $f['policy'] = new class($f['identity_map'], $f['board_map'], $company->id) implements SourceEventPolicy
    {
        public ?Closure $afterOriginal = null;

        public ?Closure $afterAuthorization = null;

        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, array $context): void
        {
            abort_unless($batch->source_account === '8800' && $identity->id === $this->identityId && $board->id === $this->boardId && $board->board_id === '2200'
                && $board->target_id === (string) $this->companyId && $identity->target_id === (string) $this->companyId && $context['role'] === 'vault-review', 403);
            if ($this->afterAuthorization !== null) {
                ($this->afterAuthorization)();
            }
        }

        public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, array $context, SourceActivityOriginals $originals): void
        {
            $this->authorize($actor, $batch, $identity, $board, $context);
            abort_unless($originals->metadata() === $context['metadata'], 403);
            if ($this->afterOriginal !== null) {
                ($this->afterOriginal)();
            }
        }
    };
    if ($register) {
        app(SourceEventSources::class)->register('fixture-vault-event', 'vault-review', $f['policy']);
    }
    $answer = 'Fictional shared phrase';
    app(Riddle::class)->configure(Enrollment::installation(), 'Fictional question?', $answer, $answer);
    app(Riddle::class)->approve(Enrollment::installation(), $user);
    $request = Request::create('/vault/api/source-activity', 'POST');
    $store = new Store('fictional-events', new ArraySessionHandler(120), Str::random(40));
    $store->start();
    $request->setLaravelSession($store);
    $request->setUserResolver(fn () => $user);
    $challenge = app(Unlocks::class)->emailStart($request);
    $notification = Notification::sent($user, EmailChallenge::class)->last();
    parse_str(parse_url($notification->url, PHP_URL_FRAGMENT), $fragment);
    app(Unlocks::class)->email($request, ['challenge_id' => $challenge['challenge_id'], 'token' => $fragment['token']]);
    app(Unlocks::class)->factor($request, ['challenge_id' => $challenge['challenge_id'], 'answer' => $answer]);

    return [...$f, 'request' => $request];
}

function vsaRetain(array $f): array
{
    return app(SourceEvents::class)->preserve($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['key'], $f['context'], $f['payload']);
}
function vsaRead(array $f): array
{
    return app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['context']);
}

it('retains exact opaque activity once encrypted with real original actor ticks and no ordinary visibility', function () {
    $f = vsaFixture();
    $counts = [Lead::count(), Activity::count()];
    $grant = UnlockGrant::sole()->getAttributes();
    $r = vsaRetain($f);
    $item = Item::findOrFail($r['item_id']);
    expect($r['state'])->toBe('verified')->and(vsaRead($f)['originals'])->toBe($f['payload'])
        ->and($item->encrypted_payload)->not->toContain('FICTIONAL-SECRET-EVENT', '12345678901234567890')
        ->and([Lead::count(), Activity::count()])->toBe($counts)->and(UnlockGrant::sole()->getAttributes())->toBe($grant)
        ->and($item->company_id)->toBe($f['company']->id)->and($item->level)->toBe(1)->and($item->type)->toBe('note')
        ->and(Access::items($f['user'])->count())->toBe(0)->and(Access::allowed($f['user'], 'read', $item))->toBeFalse()
        ->and(Access::allowed($f['user'], 'update', $item))->toBeFalse()->and(Access::allowed($f['user'], 'delete', $item))->toBeFalse()
        ->and(Access::allowed($f['user'], 'files.upload', $item))->toBeFalse();
    expect(fn () => app(Records::class)->content($f['request'], $item->id))->toThrow(HttpException::class);
    expect(json_encode(DB::table('vault_audits')->get()))->not->toContain('FICTIONAL-SECRET-EVENT');
});

it('recognizes lost acknowledgement and alias request keys without cloning a matched event', function () {
    $f = vsaFixture();
    $a = vsaRetain($f);
    $b = vsaRetain($f);
    $f['key'] = (string) Str::uuid();
    $c = vsaRetain($f);
    expect($a['item_id'])->toBe($b['item_id'], $c['item_id'])->and(Item::count())->toBe(1)
        ->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(1)->and($c['receipt']['replayed_from_id'])->not->toBeNull()
        ->and(vsaRead($f)['originals'])->toBe($f['payload']);
});

it('refuses unregistered roles and ordinary custodian labels before a protected write', function () {
    $f = vsaFixture(false);
    expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    app(SourceEventSources::class)->register('fixture-vault-event', 'vault-review', $f['policy']);
    $f['context']['whole_owner'] = 'marketing';
    expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('refuses canonical events owned by another module before loading retained raw data', function () {
    $f = vsaFixture();
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], ['board_id' => '2200', 'entity_type' => 'activity-event', 'entity_id' => 'event-fixture', 'target_role' => 'source-activity', 'relation_key' => 'canonical'],
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('a', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key, ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => '999', 'result_fingerprint' => str_repeat('b', 64)]);
    expect(fn () => vsaRetain($f))->toThrow(HttpException::class)->and(fn () => vsaRead($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Operation::where('mapping_id', $r['mapping_id'])->count())->toBe(1);
});

it('keeps provider matches distinct from exclusive ownership and refuses unproven reference changes', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $f['context']['evidence']['provider_matches'][0]['item_id'] = 'unselected-item';
    expect(fn () => vsaRead($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(1);
});

it('rolls back native note and claim on exact grant expiry during original validation', function () {
    $f = vsaFixture();
    $expiry = UnlockGrant::sole()->expires_at;
    $f['policy']->afterOriginal = fn () => $this->travelTo($expiry);
    expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('rolls back when imports access is revoked during original validation', function () {
    $f = vsaFixture();
    $f['policy']->afterOriginal = function () use ($f) {
        $f['user']->revokePermissionTo('imports.manage');
        Role::findByName('Administrator')->revokePermissionTo('imports.manage');
    };
    expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('refuses tampered retained ciphertext without creating a replacement or exposing source values', function () {
    $f = vsaFixture();
    $r = vsaRetain($f);
    DB::table('vault_items')->where('id', $r['item_id'])->update(['encrypted_payload' => 'tampered']);
    expect(fn () => vsaRead($f))->toThrow(HttpException::class)->and(fn () => vsaRetain($f))->toThrow(HttpException::class);
    expect(Item::count())->toBe(1)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(1);
});

it('never silently truncates an original beyond native note limits', function () {
    $f = vsaFixture();
    $f['payload']['data'] = str_repeat('fictional ', 80000);
    expect(fn () => vsaRetain($f))->toThrow(ValidationException::class);
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('emits zero bytes if the normal grant expires after export response creation', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $response = app(SourceEvents::class)->export($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['context']);
    $this->travelTo(UnlockGrant::sole()->expires_at);
    $error = null;
    ob_start();
    try {
        ($response->getCallback())();
    } catch (StreamedResponseException $caught) {
        $error = $caught;
    } finally {
        $output = ob_get_clean();
    }
    expect($output)->toBe('')->and($error)->toBeInstanceOf(StreamedResponseException::class)->and($error->getInnerException()->getStatusCode())->toBe(423);
});

it('refuses the whole original when the native company or Vault action grant is lost', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $f['user']->revokePermissionTo('vault.read');
    expect(fn () => vsaRead($f))->toThrow(HttpException::class);
    expect(Access::items($f['user'])->count())->toBe(0);
});

it('retains its immutable plaintext proof across legitimate Vault key rotation', function () {
    $f = vsaFixture();
    $r = vsaRetain($f);
    $old = Item::findOrFail($r['item_id'])->encrypted_payload;
    config(['vault.active_key' => 'fictional-next', 'vault.keys.fictional-next' => base64_encode(random_bytes(32))]);
    app(Rotation::class)->run(true);
    expect(Item::findOrFail($r['item_id'])->encrypted_payload)->not->toBe($old)
        ->and(vsaRead($f)['originals'])->toBe($f['payload'])->and(vsaRetain($f)['item_id'])->toBe($r['item_id']);
});

it('retains the committed original after a real lost acknowledgement and safely replays without a duplicate', function () {
    $f = vsaFixture();
    Event::listen(TransactionCommitted::class, function ($event) {
        if ($event->connection->transactionLevel() === 0 && Item::count() === 1) {
            throw new RuntimeException('Fictional lost acknowledgement');
        }
    });
    try {
        expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect(Item::count())->toBe(1)->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->sole()->state)->toBe('verified');
    expect(vsaRetain($f)['state'])->toBe('verified')->and(vsaRead($f)['originals'])->toBe($f['payload'])->and(Item::count())->toBe(1);
});

it('rolls back a late native reference change together with the encrypted note and final receipt', function () {
    $f = vsaFixture();
    $other = app(Identities::class)->create($f['user'], 'contacts', ['name' => 'Tamar Shalev']);
    $dispatcher = Item::getEventDispatcher();
    Item::setEventDispatcher(clone $dispatcher);
    Item::created(fn () => Lead::whereKey($f['lead']->id)->update(['contact_id' => $other->id]));
    try {
        expect(fn () => vsaRetain($f))->toThrow(HttpException::class);
    } finally {
        Item::setEventDispatcher($dispatcher);
    }
    expect(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0)
        ->and(Lead::findOrFail($f['lead']->id)->contact_id)->toBe($f['contact']->id);
});

it('keeps an ordinary native note visible and editable while the event note remains hidden', function () {
    $f = vsaFixture();
    $r = vsaRetain($f);
    $write = clone $f['request'];
    $write->headers->set('Content-Type', 'application/json');
    $write->setJson(new InputBag(['customer_type' => 'companies', 'customer_id' => $f['company']->id, 'title' => 'Fictional ordinary note', 'type' => 'note', 'level' => 1,
        'payload' => ['fields' => [['id' => 'note.content', 'label' => 'Secure content', 'type' => 'secret_multiline', 'value' => 'Fictional ordinary value', 'order' => 0, 'hidden' => true]], 'notes' => '']]));
    $ordinary = app(Records::class)->create($write);
    expect(Access::items($f['user'])->pluck('id')->all())->toBe([$ordinary->id])
        ->and(Access::allowed($f['user'], 'update', $ordinary))->toBeTrue()
        ->and(app(Records::class)->content($f['request'], $ordinary->id)['payload']['fields'][0]['value'])->toBe('Fictional ordinary value')
        ->and(Item::count())->toBe(2)->and($ordinary->id)->not->toBe($r['item_id']);
});

it('quarantines a changed original without overwriting the accepted encrypted target', function () {
    $f = vsaFixture();
    $r = vsaRetain($f);
    $cipher = Item::findOrFail($r['item_id'])->encrypted_payload;
    $f['key'] = (string) Str::uuid();
    $f['payload']['data'] = 'Fictional changed original';
    $conflict = vsaRetain($f);
    expect($conflict['state'])->toBe('conflict')->and($conflict['item_id'])->toBeNull()
        ->and(Item::count())->toBe(1)->and(Item::findOrFail($r['item_id'])->encrypted_payload)->toBe($cipher)
        ->and(Access::items($f['user'])->count())->toBe(0);
});

it('emits zero export bytes when canonical custody becomes conflicted during the raw policy', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $response = app(SourceEvents::class)->export($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['context']);
    $f['policy']->afterOriginal = fn () => Mapping::where('entity_type', 'activity-event')->update(['state' => 'conflict']);
    $error = null;
    ob_start();
    try {
        ($response->getCallback())();
    } catch (StreamedResponseException $caught) {
        $error = $caught;
    } finally {
        $output = ob_get_clean();
    }
    expect($output)->toBe('')->and($error)->toBeInstanceOf(StreamedResponseException::class)
        ->and($error->getInnerException()->getStatusCode())->toBe(409)
        ->and(Item::count())->toBe(1)->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->sole()->state)->toBe('verified');
});

function vsaReviews(array $f): SourceEventReviewResolver
{
    $resolver = new class($f) implements SourceEventReviewResolver
    {
        public bool $enabled = true;

        public array $context;

        public function __construct(private array $f)
        {
            $this->context = $f['context'];
        }

        public function resolve(Batch $origin, Mapping $canonical, Operation $accepted): ?array
        {
            abort_unless($origin->id === $this->f['batch']['id'] && $canonical->entity_id === $this->f['context']['metadata']['id']
                && $accepted->mapping_id === $canonical->id && $accepted->state === 'verified', 403);

            return $this->enabled ? ['identity_mapping_id' => $this->f['identity_map'], 'board_mapping_id' => $this->f['board_map'], 'context' => $this->context] : null;
        }
    };
    app(SourceEventReviews::class)->register('fixture-vault-event', $resolver);

    return $resolver;
}

function vsaReviewId(): int
{
    return (int) Mapping::where('entity_type', 'activity-event')->sole()->id;
}

function vsaReviewBytes($response): array
{
    $error = null;
    ob_start();
    try {
        ($response->getCallback())();
    } catch (StreamedResponseException $caught) {
        $error = $caught;
    } finally {
        $output = ob_get_clean();
    }

    $inner = $error?->getInnerException();

    return [$output, $inner instanceof AuthorizationException ? 403 : $inner?->getStatusCode()];
}

it('review defaults deny even a retained original until a server metadata resolver is registered', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $reviews = app(SourceEventReviews::class);
    $before = [Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()];
    expect($reviews->listing($f['request']))->toBe(['items' => [], 'next_cursor' => null]);
    expect(fn () => $reviews->entry($f['request'], vsaReviewId()))->toThrow(HttpException::class);
    expect([Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()])->toBe($before);
});

it('review lists only authorized metadata without decrypting and reveals exact originals only on explicit reads', function () {
    $f = vsaFixture();
    $retained = vsaRetain($f);
    vsaReviews($f);
    $reviews = app(SourceEventReviews::class);
    $before = [Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()];
    $page = $reviews->listing($f['request']);
    expect($page['items'])->toHaveCount(1)->and($page['items'][0]['event_id'])->toBe('event-fixture')
        ->and($page['items'][0]['original_time'])->toBe($f['payload']['metadata']['created_at'])
        ->and(json_encode($page))->not->toContain('FICTIONAL-SECRET-EVENT', 'data', 'context', $retained['item_id']);
    expect($reviews->entry($f['request'], vsaReviewId())['originals'])->toBe($f['payload']);
    [$bytes, $error] = vsaReviewBytes($reviews->export($f['request'], vsaReviewId()));
    expect($error)->toBeNull()->and(json_decode($bytes, true)['originals']['data'])->toBe($f['payload']['data'])
        ->and(json_decode($bytes, true)['originals']['metadata'])->toEqual($f['payload']['metadata']);
    $cipher = Item::findOrFail($retained['item_id'])->encrypted_payload;
    DB::table('vault_items')->where('id', $retained['item_id'])->update(['encrypted_payload' => 'fictional-corruption']);
    expect($reviews->listing($f['request']))->toBe($page);
    expect(fn () => $reviews->entry($f['request'], vsaReviewId()))->toThrow(HttpException::class);
    DB::table('vault_items')->where('id', $retained['item_id'])->update(['encrypted_payload' => $cipher]);
    expect([Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()])->toBe($before)
        ->and(Access::items($f['user'])->count())->toBe(0);
});

it('review refuses source context supplied by a caller and never enables a write route', function () {
    $f = vsaFixture();
    vsaRetain($f);
    vsaReviews($f);
    $request = clone $f['request'];
    $request->headers->set('Content-Type', 'application/json');
    $request->setJson(new InputBag(['context' => $f['context'], 'identity_mapping_id' => $f['identity_map']]));
    expect(fn () => app(SourceEventReviewController::class)->entry($request, app(SourceEventReviews::class), vsaReviewId()))->toThrow(HttpException::class);
    $unauthorized = $this->getJson('/vault/api/source-history')->assertUnauthorized();
    expect($unauthorized->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $this->actingAs($f['user'])->getJson('/vault/api/source-history')->assertStatus(423);
    $this->postJson('/vault/api/source-history', [])->assertStatus(405);
    expect(Item::count())->toBe(1)->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(1);
});

it('review refuses a server resolver that substitutes the event or account-board context', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $resolver = vsaReviews($f);
    $resolver->context['metadata']['id'] = 'another-event';
    expect(fn () => app(SourceEventReviews::class)->entry($f['request'], vsaReviewId()))->toThrow(HttpException::class);
    $resolver->context = $f['context'];
    $resolver->context['evidence']['provider_matches'][0]['board_id'] = 'another-board';
    expect(fn () => app(SourceEventReviews::class)->entry($f['request'], vsaReviewId()))->toThrow(HttpException::class);
    expect(Item::count())->toBe(1);
});

it('review hides inaccessible reference metadata and refuses its original before decrypting', function () {
    $f = vsaFixture();
    vsaRetain($f);
    vsaReviews($f);
    $response = app(SourceEventReviews::class)->export($f['request'], vsaReviewId());
    Gate::before(fn ($user, $ability, $arguments) => $ability === 'view' && ($arguments[0] ?? null) instanceof Lead ? false : null);
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toBe([]);
    expect(fn () => app(SourceEventReviews::class)->entry($f['request'], vsaReviewId()))->toThrow(AuthorizationException::class);
    expect(vsaReviewBytes($response))->toBe(['', 403]);
});

it('review export re-resolves server approval inside the delayed stream and emits zero revoked bytes', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $resolver = vsaReviews($f);
    $response = app(SourceEventReviews::class)->export($f['request'], vsaReviewId());
    $resolver->enabled = false;
    expect(vsaReviewBytes($response))->toBe(['', 404]);
    expect(Item::count())->toBe(1)->and(Access::items($f['user'])->count())->toBe(0);
});

it('review export retains the exact fixed deadline and emits no bytes at expiry', function () {
    $f = vsaFixture();
    vsaRetain($f);
    vsaReviews($f);
    $grant = UnlockGrant::sole()->getAttributes();
    $response = app(SourceEventReviews::class)->export($f['request'], vsaReviewId());
    $this->travelTo(UnlockGrant::sole()->expires_at);
    expect(vsaReviewBytes($response))->toBe(['', 423]);
    expect(UnlockGrant::count())->toBe(0)->and(Item::count())->toBe(1)
        ->and(CarbonImmutable::parse($grant['issued_at'])->diffInSeconds(CarbonImmutable::parse($grant['expires_at'])))->toEqual(300);
});

it('review export rechecks resolver and canonical custody after original policy authorization', function () {
    $f = vsaFixture();
    vsaRetain($f);
    $resolver = vsaReviews($f);
    $response = app(SourceEventReviews::class)->export($f['request'], vsaReviewId());
    $f['policy']->afterOriginal = function () use ($resolver) {
        $resolver->enabled = false;
    };
    expect(vsaReviewBytes($response))->toBe(['', 404]);
    $resolver->enabled = true;
    $f['policy']->afterOriginal = null;
    $response = app(SourceEventReviews::class)->export($f['request'], vsaReviewId());
    Mapping::whereKey(vsaReviewId())->update(['state' => 'conflict']);
    expect(vsaReviewBytes($response))->toBe(['', 404]);
    expect(Item::count())->toBe(1)->and(Access::items($f['user'])->count())->toBe(0);
});

it('review withholds metadata when a reference Gate is revoked during source policy authorization', function () {
    $f = vsaFixture();
    vsaRetain($f);
    vsaReviews($f);
    $denyReference = false;
    Gate::before(function ($user, $ability, $arguments) use (&$denyReference) {
        return $denyReference && $ability === 'view' && ($arguments[0] ?? null) instanceof Lead ? false : null;
    });
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toHaveCount(1);
    $f['policy']->afterAuthorization = function () use (&$denyReference) {
        $denyReference = true;
    };
    $before = [Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()];
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toBe([]);
    expect([Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()])->toBe($before);
});

it('review refreshes cached user permissions before returning metadata after a policy-time revocation', function () {
    $f = vsaFixture();
    vsaRetain($f);
    vsaReviews($f);
    $before = [Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()];
    $f['policy']->afterAuthorization = function () use ($f) {
        $permissions = Permission::whereIn('name', ['leads.view.all', 'leads.view.own'])->pluck('id');
        // Simulate a concurrent database ACL change without firing the grant-revocation listener.
        DB::table('model_has_permissions')->where('model_type', $f['user']->getMorphClass())->where('model_id', $f['user']->id)->whereIn('permission_id', $permissions)->delete();
        DB::table('role_has_permissions')->whereIn('role_id', $f['user']->roles->pluck('id'))->whereIn('permission_id', $permissions)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    };
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toBe([]);
    expect([Item::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()])->toBe($before);
    expect($f['user']->fresh()->can('vault.read'))->toBeTrue()->and($f['user']->fresh()->can('leads.view.all'))->toBeFalse();
});

it('review paginates twenty-six denied candidates without exposing their mapping positions or granting access', function () {
    $f = vsaFixture();
    for ($index = 0; $index < 26; $index++) {
        $candidate = $f;
        $candidate['key'] = (string) Str::uuid();
        $candidate['context']['metadata']['id'] = 'denied-event-'.$index;
        $candidate['payload']['metadata']['id'] = 'denied-event-'.$index;
        vsaRetain($candidate);
    }
    $resolver = new class implements SourceEventReviewResolver
    {
        public int $calls = 0;

        public function resolve(Batch $origin, Mapping $canonical, Operation $accepted): ?array
        {
            $this->calls++;

            return null;
        }
    };
    $reviews = app(SourceEventReviews::class);
    $reviews->register('fixture-vault-event', $resolver);
    $counts = [Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()];
    $page = $reviews->listing($f['request']);
    expect(array_keys($page))->toBe(['items', 'next_cursor'])->and($page['items'])->toBe([])
        ->and($page['next_cursor'])->toBeString()->and(ctype_digit($page['next_cursor']))->toBeFalse()
        ->and($resolver->calls)->toBe(25)->and(json_encode($page))->not->toContain('denied-event-', 'next_after', 'mapping_id');
    $position = json_decode(Crypt::decryptString($page['next_cursor']), true, 8, JSON_THROW_ON_ERROR);
    $ids = Mapping::where('entity_type', 'activity-event')->orderBy('id')->pluck('id');
    expect($position['after'])->toBe($ids[24])->and($position['boundary'])->toBe($f['boundary']);
    expect($reviews->listing($f['request'], $page['next_cursor']))->toBe(['items' => [], 'next_cursor' => null])
        ->and($resolver->calls)->toBe(26);
    $badTokens = [(string) $ids[24], substr($page['next_cursor'], 0, -4).'AAAA', str_repeat('x', 2049),
        Crypt::encryptString(json_encode([...$position, 'boundary' => str_repeat('0', 64)])),
        Crypt::encryptString(json_encode([...$position, 'purpose' => 'another-list']))];
    foreach ($badTokens as $token) {
        try {
            $reviews->listing($f['request'], $token);
            $status = null;
        } catch (HttpException $error) {
            $status = $error->getStatusCode();
        }
        expect($status)->toBe(422);
    }
    $request = clone $f['request'];
    $request->query->set('after', (string) $ids[24]);
    expect(fn () => app(SourceEventReviewController::class)->index($request, $reviews))->toThrow(HttpException::class);
    expect([Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count(), UnlockGrant::sole()->getAttributes()])->toBe($counts)
        ->and(Access::items($f['user'])->count())->toBe(0);
    $this->travelTo(UnlockGrant::sole()->expires_at);
    try {
        $reviews->listing($f['request'], $page['next_cursor']);
        $status = null;
    } catch (HttpException $error) {
        $status = $error->getStatusCode();
    }
    expect($status)->toBe(423);
});

it('rechecks a nested Contact company for a Lead-only provider match before releasing Vault bytes', function (bool $revokeCompany) {
    $f = vsaFixture();
    $other = app(Identities::class)->create($f['user'], 'companies', ['name' => 'Galil Office']);
    if ($revokeCompany) {
        Contact::whereKey($f['contact']->id)->update(['company_id' => $other->id]);
    }
    expect($f['context']['evidence']['provider_matches'])->toHaveCount(1)
        ->and($f['context']['evidence']['interpreted_references'])->toBe([]);
    vsaRetain($f);
    expect(vsaRead($f)['originals'])->toBe($f['payload']);
    $grant = UnlockGrant::sole()->getAttributes();
    $counts = [Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()];
    $response = app(SourceEvents::class)->export($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['context']);
    $denied = false;
    Gate::before(function ($user, $ability, $arguments) use ($other, &$denied) {
        $target = $arguments[0] ?? null;

        return $denied && $ability === 'view' && $target instanceof Company && $target->id === $other->id ? false : null;
    });
    $f['policy']->afterOriginal = function () use ($f, $other, $revokeCompany, &$denied) {
        if ($revokeCompany) {
            $denied = true;
        } else {
            Contact::whereKey($f['contact']->id)->update(['company_id' => $other->id]);
        }
    };
    $error = null;
    ob_start();
    try {
        ($response->getCallback())();
    } catch (StreamedResponseException $caught) {
        $error = $caught->getInnerException();
    } finally {
        $bytes = ob_get_clean();
    }
    expect($bytes)->toBe('')->and($error)->not->toBeNull()
        ->and($error instanceof AuthorizationException ? 403 : $error?->getStatusCode())->toBe($revokeCompany ? 403 : 409)
        ->and([Item::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()])->toBe($counts)
        ->and(UnlockGrant::sole()->getAttributes())->toBe($grant)
        ->and($f['lead']->fresh()->contact_id)->toBe($f['contact']->id)->and($f['lead']->fresh()->company_id)->toBe($f['company']->id);
})->with(['association changed' => false, 'company access revoked' => true]);

function maiFixture($test, int $count = 2): array
{
    $f = vsaFixture(false, 'monday');
    $directory = realpath(sys_get_temp_dir()).'/fictional-activity-'.bin2hex(random_bytes(12));
    mkdir($directory, 0700);
    $test->activityDirectories[] = $directory;
    $contexts = $keys = $rows = $requests = [];
    for ($i = 0; $i < $count; $i++) {
        $context = $f['context'];
        $context['role'] = MondayActivityCatalog::ROLE;
        $context['whole_owner'] = 'unknown';
        $context['review_flags'] = ['source_activity_review_required', 'migration_pending_review', 'whole_owner_unclassified'];
        $context['metadata']['id'] = 'fictional-event-'.$i;
        $uuid = (string) Str::uuid();
        $contexts[] = ['request_key' => $uuid, 'context' => $context];
        $requests[] = $uuid;
        $keys[] = MondayActivityCatalog::key('2200', $context['metadata']['id']);
        $rows[] = [...$context['metadata'], 'data' => $f['payload']['data']];
    }
    $shard = $directory.'/activity-1111111111111111.json';
    file_put_contents($shard, json_encode(['version' => 1, 'events' => $contexts], JSON_THROW_ON_ERROR));
    chmod($shard, 0600);
    $manifest = ['version' => 1, 'approved' => true, 'installation_id' => 'fictional-source-activity', 'boundary' => $f['boundary'], 'provider' => 'monday', 'account_id' => '8800',
        'api_version' => '2026-10', 'code_revision' => $f['batch']['code_revision'], 'mapping_revision' => $f['batch']['mapping_revision'], 'plan_revision' => $f['batch']['plan_revision'],
        'batch_key' => $f['batch']['id'], 'identity_mapping_id' => $f['identity_map'], 'total' => $count,
        'shards' => [['file' => basename($shard), 'sha256' => hash_file('sha256', $shard), 'board_id' => '2200', 'item_id' => '2001',
            'from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-01T00:00:00Z', 'page' => 1, 'limit' => 100, 'board_mapping_id' => $f['board_map'], 'event_keys' => $keys, 'request_keys' => $requests]]];
    $path = $directory.'/catalog.json';
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
    chmod($path, 0600);
    config(['vault.monday_activity_catalog_file' => $path, 'vault.monday_activity_catalog_sha256' => hash_file('sha256', $path), 'vault.monday_token_file' => $directory.'/token.json']);
    $token = 'fictional-not-a-source-token-123456';
    app(MondayToken::class)->configure('fictional-source-activity', $token, $token);
    MondayActivityRegistration::register();
    $client = new class($rows)
    {
        public int $calls = 0;

        public ?Closure $during = null;

        public ?string $failure = null;

        public array $items = ['2001'];

        public bool $archived = false;

        public function __construct(public array $rows) {}

        public function query(string $query, array $variables, int $limit): array
        {
            expect($query)->toContain('query BaseCrmVaultActivityPage', 'activity_logs', ' data ')
                ->and($variables)->toBe(['boards' => ['2200'], 'items' => $this->items, 'from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-01T00:00:00Z', 'page' => 1, 'limit' => 100])
                ->and($limit)->toBe(1048576)->and(config('services.monday.token'))->toBe('fictional-not-a-source-token-123456');
            $this->calls++;
            if ($this->during) {
                ($this->during)($this);
            }

            if ($this->archived && ! str_contains($query, 'boards(ids:$boards,limit:1,state:all)')) {
                return ['ok' => true, 'data' => ['me' => ['account' => ['id' => '8800']], 'version' => ['value' => '2026-10'], 'boards' => []]];
            }

            return $this->failure ? ['ok' => false, 'error' => $this->failure] : ['ok' => true, 'data' => ['me' => ['account' => ['id' => '8800']], 'version' => ['value' => '2026-10'], 'boards' => [['id' => '2200', 'activity_logs' => $this->rows]]]];
        }
    };
    app()->instance(ReadOnlyClient::class, $client);

    return [...$f, 'directory' => $directory, 'manifest' => $manifest, 'contexts' => $contexts, 'rows' => $rows, 'client' => $client];
}

function maiRequest(array $f, string $key): Request
{
    $request = clone $f['request'];
    $request->headers->set('Content-Type', 'application/json');
    $request->setJson(new InputBag(['request_key' => $key]));

    return $request;
}

it('activity import retains a real bounded page encrypted under unknown pending custody and replays without refetch', function () {
    $f = maiFixture($this);
    $before = [Lead::count(), Activity::count(), UnlockGrant::sole()->getAttributes()];
    $key = (string) Str::uuid();
    $import = app(MondayActivityImport::class);
    expect($import->status($f['request']))->toMatchArray(['total' => 2, 'accepted' => 0, 'pending' => 2, 'blocked' => 0, 'minimum_remaining_seconds' => 45, 'maximum_per_request' => 100]);
    $result = $import->next(maiRequest($f, $key));
    expect($result)->toMatchArray(['state' => 'verified', 'accepted' => 2, 'pending' => 0, 'blocked' => 0, 'pending_request_key' => null, 'accepted_in_request' => 2, 'replayed' => false]);
    expect($f['client']->calls)->toBe(2)->and(Item::count())->toBe(2)->and(Access::items($f['user'])->count())->toBe(0);
    foreach ($f['contexts'] as $entry) {
        $stored = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $entry['context']);
        expect($stored['originals']['data'])->toBe($f['payload']['data'])->and($stored['context']['whole_owner'])->toBe('unknown');
    }
    expect($import->next(maiRequest($f, $key)))->toMatchArray(['replayed' => true, 'accepted' => 2]);
    expect($f['client']->calls)->toBe(2)->and([Lead::count(), Activity::count(), UnlockGrant::sole()->getAttributes()])->toBe($before)
        ->and(file_get_contents($f['directory'].'/activity-progress-'.config('vault.monday_activity_catalog_sha256').'.json'))->not->toContain('FICTIONAL-SECRET-EVENT', '12345678901234567890', 'ciphertext');
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toHaveCount(2);
});

it('activity import preserves pending UUID on a transport error and resumes the same page', function () {
    $f = maiFixture($this, 1);
    $f['client']->failure = 'network_error';
    $key = (string) Str::uuid();
    $import = app(MondayActivityImport::class);
    expect(fn () => $import->next(maiRequest($f, $key)))->toThrow(MondaySourceFailure::class);
    expect($import->status($f['request']))->toMatchArray(['accepted' => 0, 'pending_request_key' => $key]);
    $f['client']->failure = null;
    expect($import->next(maiRequest($f, $key)))->toMatchArray(['state' => 'verified', 'accepted' => 1]);
    expect(Item::count())->toBe(1)->and($f['client']->calls)->toBe(3);
});

it('activity import refuses changed source strings between full reads without a native note', function () {
    $f = maiFixture($this, 1);
    $f['client']->during = function ($client) {
        if ($client->calls === 2) {
            $client->rows[0]['data'] .= 'changed';
        }
    };
    $result = app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid()));
    expect($result)->toMatchArray(['state' => 'review_required', 'accepted' => 0, 'blocked' => 1, 'blocked_reason' => 'source_changed'])
        ->and(Item::count())->toBe(0);
});

it('activity import marks recognized prohibited and oversized originals pending without claiming retention', function () {
    $f = maiFixture($this);
    $f['client']->rows[0]['data'] = '{"cvv":"fictional-prohibited"}';
    $f['client']->rows[1]['data'] = str_repeat('fictional ', 50000);
    $result = app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid()));
    expect($result)->toMatchArray(['state' => 'review_required', 'accepted' => 0, 'pending' => 0, 'blocked' => 2])
        ->and(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('activity import reconciles a committed lost acknowledgement from canonical notes before another source read', function () {
    $f = maiFixture($this, 1);
    $key = (string) Str::uuid();
    $import = app(MondayActivityImport::class);
    Event::listen(TransactionCommitted::class, function ($event) {
        if ($event->connection->transactionLevel() === 0 && Item::count() === 1) {
            throw new RuntimeException('fictional lost acknowledgement');
        }
    });
    try {
        expect(fn () => $import->next(maiRequest($f, $key)))->toThrow(HttpException::class);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect(Item::count())->toBe(1)->and($import->status($f['request'])['accepted'])->toBe(1);
    $result = $import->next(maiRequest($f, $key));
    expect($result)->toMatchArray(['state' => 'verified', 'accepted' => 1])->and(Item::count())->toBe(1)->and($f['client']->calls)->toBe(2);
});

it('activity import stops at45seconds before any source request and refuses late source expiry', function () {
    $f = maiFixture($this, 1);
    $expiry = UnlockGrant::sole()->expires_at;
    $key = (string) Str::uuid();
    $this->travelTo($expiry->subSeconds(45));
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, $key)))->toThrow(HttpException::class);
    expect($f['client']->calls)->toBe(0)->and(Item::count())->toBe(0);
    $this->travelBack();
    $f['client']->during = fn () => $this->travelTo($expiry);
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, $key)))->toThrow(HttpException::class);
    expect($f['client']->calls)->toBe(1)->and(Item::count())->toBe(0);
});

it('activity import retains100 notes in one bounded page under the same grant', function () {
    $f = maiFixture($this, 100);
    $started = microtime(true);
    $grant = UnlockGrant::sole()->getAttributes();
    $r = app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid()));
    expect($r)->toMatchArray(['state' => 'verified', 'accepted' => 100, 'accepted_in_request' => 100, 'pending' => 0, 'blocked' => 0])
        ->and(Item::count())->toBe(100)->and($f['client']->calls)->toBe(2)
        ->and(UnlockGrant::sole()->getAttributes())->toBe($grant)->and(Access::items($f['user'])->count())->toBe(0);
    fwrite(STDOUT, json_encode(['fictional_100_note_seconds' => round(microtime(true) - $started, 3), 'peak_MiB' => round(memory_get_peak_usage(true) / 1048576, 1)]).PHP_EOL);
});

it('activity import rolls back only the late note when the original grant expires during a page', function () {
    $f = maiFixture($this);
    $expiry = UnlockGrant::sole()->expires_at;
    $dispatcher = Item::getEventDispatcher();
    Item::setEventDispatcher(clone $dispatcher);
    Item::created(function () use ($expiry) {
        if (Item::count() === 2) {
            $this->travelTo($expiry);
        }
    });
    try {
        expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow(HttpException::class);
    } finally {
        Item::setEventDispatcher($dispatcher);
    }
    expect(Item::count())->toBe(1)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(1)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(1);
    $state = json_decode(file_get_contents($f['directory'].'/activity-progress-'.config('vault.monday_activity_catalog_sha256').'.json'), true);
    expect(count($state['events']))->toBe(1)->and(array_values($state['jobs'])[0]['state'])->toBe('running');
});

it('activity import refuses missing context permission before any source read', function () {
    $f = maiFixture($this, 1);
    Gate::before(fn ($user, $ability, $arguments) => ($arguments[0] ?? null) instanceof Lead ? false : null);
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow(AuthorizationException::class);
    expect($f['client']->calls)->toBe(0)->and(Item::count())->toBe(0);
});

it('activity import refuses catalog tampering and free caller selectors before source data', function () {
    $f = maiFixture($this, 1);
    $request = maiRequest($f, (string) Str::uuid());
    $request->json()->set('source_id', 'unselected');
    expect(fn () => app(MondayActivityImport::class)->next($request))->toThrow(HttpException::class);
    config(['vault.monday_activity_catalog_sha256' => str_repeat('0', 64)]);
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and($f['client']->calls)->toBe(0);
});

it('activity import does not adopt corrupted encrypted targets on acknowledged replay', function () {
    $f = maiFixture($this, 1);
    $key = (string) Str::uuid();
    $import = app(MondayActivityImport::class);
    $import->next(maiRequest($f, $key));
    DB::table('vault_items')->update(['encrypted_payload' => 'fictional-corruption']);
    expect(fn () => $import->next(maiRequest($f, $key)))->toThrow(HttpException::class);
    expect(Item::count())->toBe(1)->and($f['client']->calls)->toBe(2);
});

it('activity import snapshot returns only fresh bound grant metadata without UI challenge queries', function () {
    $f = vsaFixture();
    $before = UnlockGrant::sole()->getAttributes();
    $challengeQueries = 0;
    DB::listen(function ($query) use (&$challengeQueries) {
        if (str_contains($query->sql, 'vault_challenges')) {
            $challengeQueries++;
        }
    });
    $proof = app(Unlocks::class)->importGrantSnapshot($f['request']);
    expect(array_keys($proof))->toBe(['actor', 'session', 'grant', 'fingerprint', 'issued', 'expires'])
        ->and($proof['actor'])->toBe((string) $f['user']->id)->and($proof['grant'])->toBe($before['id'])
        ->and($challengeQueries)->toBe(0)->and(UnlockGrant::sole()->getAttributes())->toBe($before);
    expect(ImportWindow::require($f['request'])->expiresAt->toISOString())->toBe($proof['expires']);
});

it('activity import snapshot rejects fresh role member riddle and mode revocation without cached authority', function (string $change) {
    $f = vsaFixture();
    ImportWindow::require($f['request']);
    if ($change === 'role') {
        $ids = Permission::where('name', 'vault.read')->pluck('id');
        DB::table('model_has_permissions')->where('model_type', $f['user']->getMorphClass())->where('model_id', $f['user']->id)->whereIn('permission_id', $ids)->delete();
        DB::table('role_has_permissions')->whereIn('role_id', $f['user']->roles->pluck('id'))->whereIn('permission_id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    } elseif ($change === 'member') {
        $member = Enrollment::member($f['user']);
        $member->update(['factor_generation' => $member->factor_generation + 1]);
    } elseif ($change === 'riddle') {
        app(Riddle::class)->configure(Enrollment::installation(), 'Fictional new question?', 'Fictional replacement phrase', 'Fictional replacement phrase');
    } else {
        config(['vault.auth_mode' => 'password_email_totp']);
    }
    expect(fn () => ImportWindow::require($f['request']))->toThrow(HttpException::class);
})->with(['role', 'member', 'riddle', 'mode']);

it('activity import snapshot refuses replacement same-session and changed-deadline grants for an existing request', function (bool $replace) {
    $f = vsaFixture();
    $captured = ImportWindow::require($f['request']);
    $grant = UnlockGrant::sole();
    $attributes = $grant->getAttributes();
    $issued = now()->toImmutable();
    if ($replace) {
        $grant->delete();
        $attributes['id'] = (string) Str::uuid();
    }
    $attributes['issued_at'] = $issued;
    $attributes['expires_at'] = $issued->addSeconds(300);
    if ($replace) {
        UnlockGrant::create($attributes);
    } else {
        DB::table('vault_unlocks')->where('id', $grant->id)->update(['issued_at' => $issued, 'expires_at' => $issued->addSeconds(300)]);
    }
    // This is a genuinely valid new snapshot, but the old HTTP operation cannot adopt it.
    $fresh = app(Unlocks::class)->importGrantSnapshot($f['request']);
    expect($fresh['expires'])->not->toBe($captured->expiresAt->toISOString());
    expect(fn () => ImportWindow::require($f['request']))->toThrow(HttpException::class);
})->with(['replacement ID' => true, 'same ID new deadline' => false]);

it('activity import snapshot refuses exact expiry', function () {
    $f = vsaFixture();
    $expiry = UnlockGrant::sole()->expires_at;
    $this->travelTo($expiry);
    expect(fn () => app(Unlocks::class)->importGrantSnapshot($f['request']))->toThrow(HttpException::class);
    expect(UnlockGrant::count())->toBe(0);
});

it('activity import snapshot refuses a malformed lifetime rather than extending an unlock', function () {
    $f = vsaFixture();
    // The real schema already forbids this durable state. Project a corrupt retrieved
    // model in RAM to exercise the internal proof's independent lifetime guard.
    Event::listen('eloquent.retrieved: '.UnlockGrant::class, static function (UnlockGrant $grant): void {
        $grant->expires_at = $grant->issued_at->addSeconds(301);
    });
    expect(fn () => app(Unlocks::class)->importGrantSnapshot($f['request']))->toThrow(HttpException::class);
    expect(UnlockGrant::count())->toBe(0)->and(Item::count())->toBe(0);
});

function maiOverlap(array $f): array
{
    $proof = ['board_id' => '2200', 'item_id' => '2002', 'mapping_id' => null,
        'evidence' => [['report_sha256' => str_repeat('e', 64), 'selector_index' => 1, 'page' => 1]]];
    $f['contexts'][0]['context']['evidence']['provider_matches'][] = $proof;
    $third = $f['contexts'][0];
    $third['request_key'] = (string) Str::uuid();
    $third['context']['metadata']['id'] = 'fictional-event-2';
    $third['context']['evidence']['provider_matches'] = [$proof];
    $second = [$f['contexts'][0], $third];
    $firstPath = $f['directory'].'/'.$f['manifest']['shards'][0]['file'];
    file_put_contents($firstPath, json_encode(['version' => 1, 'events' => $f['contexts']], JSON_THROW_ON_ERROR));
    $secondPath = $f['directory'].'/activity-2222222222222222.json';
    file_put_contents($secondPath, json_encode(['version' => 1, 'events' => $second], JSON_THROW_ON_ERROR));
    chmod($secondPath, 0600);
    $f['manifest']['shards'][0]['sha256'] = hash_file('sha256', $firstPath);
    $f['manifest']['shards'][] = [...$f['manifest']['shards'][0], 'file' => basename($secondPath), 'sha256' => hash_file('sha256', $secondPath), 'item_id' => '2002',
        'event_keys' => [MondayActivityCatalog::key('2200', 'fictional-event-0'), MondayActivityCatalog::key('2200', 'fictional-event-2')],
        'request_keys' => array_column($second, 'request_key')];
    $f['manifest']['total'] = 3;
    $path = $f['directory'].'/catalog.json';
    file_put_contents($path, json_encode($f['manifest'], JSON_THROW_ON_ERROR));
    config(['vault.monday_activity_catalog_sha256' => hash_file('sha256', $path)]);

    return [...$f, 'second' => $second];
}

it('activity import retains a shared provider-match event once while checking both complete selector pages', function () {
    $f = maiOverlap(maiFixture($this));
    $import = app(MondayActivityImport::class);
    $grant = UnlockGrant::sole()->getAttributes();
    $first = $import->next(maiRequest($f, (string) Str::uuid()));
    expect($first['total'])->toBe(3)->and($first['accepted'])->toBe(2)->and($first['pending'])->toBe(1);
    $f['client']->items = ['2002'];
    $f['client']->rows = array_map(fn ($entry) => [...$entry['context']['metadata'], 'data' => $f['payload']['data']], $f['second']);
    $second = $import->next(maiRequest($f, (string) Str::uuid()));
    expect($second['accepted'])->toBe(3)->and($second['pending'])->toBe(0)->and($f['client']->calls)->toBe(4)
        ->and(Item::count())->toBe(3)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(3)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(3)
        ->and(UnlockGrant::sole()->getAttributes())->toBe($grant);
    $shared = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['contexts'][0]['context']);
    expect($shared['originals']['data'])->toBe($f['payload']['data'])->and($shared['context']['evidence']['provider_matches'])->toHaveCount(2);
});

it('activity import refuses conflicting canonical UUIDs for an overlapping selector before source data', function () {
    $f = maiOverlap(maiFixture($this));
    $f['manifest']['shards'][1]['request_keys'][0] = (string) Str::uuid();
    $path = $f['directory'].'/catalog.json';
    file_put_contents($path, json_encode($f['manifest'], JSON_THROW_ON_ERROR));
    config(['vault.monday_activity_catalog_sha256' => hash_file('sha256', $path)]);
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow(HttpException::class);
    expect(Item::count())->toBe(0)->and($f['client']->calls)->toBe(0);
});

it('activity import refuses contradictory shared context rather than weakening membership or refetching', function () {
    $f = maiOverlap(maiFixture($this));
    $f['second'][0]['context']['metadata']['event'] = 'different_event';
    $path = $f['directory'].'/'.$f['manifest']['shards'][1]['file'];
    file_put_contents($path, json_encode(['version' => 1, 'events' => $f['second']], JSON_THROW_ON_ERROR));
    $f['manifest']['shards'][1]['sha256'] = hash_file('sha256', $path);
    $catalog = $f['directory'].'/catalog.json';
    file_put_contents($catalog, json_encode($f['manifest'], JSON_THROW_ON_ERROR));
    config(['vault.monday_activity_catalog_sha256' => hash_file('sha256', $catalog)]);
    $import = app(MondayActivityImport::class);
    $import->next(maiRequest($f, (string) Str::uuid()));
    expect(fn () => $import->next(maiRequest($f, (string) Str::uuid())))->toThrow(HttpException::class);
    expect(Item::count())->toBe(2)->and($f['client']->calls)->toBe(2);
});

it('activity import refuses changed shared originals before retaining new events from an overlapping page', function () {
    $f = maiOverlap(maiFixture($this));
    $import = app(MondayActivityImport::class);
    $import->next(maiRequest($f, (string) Str::uuid()));
    $f['client']->items = ['2002'];
    $f['client']->rows = array_map(fn ($entry) => [...$entry['context']['metadata'], 'data' => $f['payload']['data']], $f['second']);
    // Both later reads agree with each other, but not with the already retained original.
    $f['client']->rows[0]['data'] = 'Fictional changed complete scalar';
    $result = $import->next(maiRequest($f, (string) Str::uuid()));
    expect($result['state'])->toBe('review_required')->and($result['blocked_reason'])->toBe('source_changed')
        ->and($result['accepted'])->toBe(2)->and($result['blocked'])->toBe(1)->and($result['pending'])->toBe(0)
        ->and(Item::count())->toBe(2)->and($f['client']->calls)->toBe(4)
        ->and(Mapping::where('entity_type', 'activity-event')->where('entity_id', 'fictional-event-2')->exists())->toBeFalse();
    $shared = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['contexts'][0]['context']);
    expect($shared['originals']['data'])->toBe($f['payload']['data']);
});

it('activity import includes an exact archived board through the approved all-state singleton query', function () {
    $f = maiFixture($this, 1);
    $f['client']->archived = true;
    $result = app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid()));
    // The fixture API omits this known board unless state:all is explicit. Its fake
    // transport separately asserts exact catalog board/item IDs, window and limit.
    expect($result['state'])->toBe('verified')->and($result['accepted'])->toBe(1)
        ->and($result['blocked'])->toBe(0)->and($f['client']->calls)->toBe(2)->and(Item::count())->toBe(1);
});

function maiBoardMetadataHash(array $entries): string
{
    return hash('sha256', SourceActivityEnvelope::json(array_map(fn ($entry) => $entry['context']['metadata'], $entries)));
}

function maiWriteCatalog(array $f): void
{
    $path = $f['directory'].'/catalog.json';
    file_put_contents($path, json_encode($f['manifest'], JSON_THROW_ON_ERROR));
    chmod($path, 0600);
    config(['vault.monday_activity_catalog_sha256' => hash_file('sha256', $path)]);
}

function maiWriteBoardPage(array &$f, int $index, array $entries): void
{
    $path = $f['directory'].'/'.$f['manifest']['shards'][$index]['file'];
    file_put_contents($path, json_encode(['version' => 1, 'events' => $entries], JSON_THROW_ON_ERROR));
    chmod($path, 0600);
    $f['manifest']['shards'][$index]['sha256'] = hash_file('sha256', $path);
}

/** Genuine Board metadata has no invented Item/provider membership or customer reference. */
function maiBoardFixture($test, bool $overlap = false, int $count = 2): array
{
    $f = maiFixture($test, $overlap ? 1 : $count);
    $f['manifest']['version'] = 2;
    $f['manifest']['shards'][0]['selector_kind'] = 'item';
    $f['manifest']['shards'][0]['selector_evidence'] = null;
    $unmatched = $overlap ? [$f['contexts'][0]] : $f['contexts'];
    foreach ($unmatched as $i => &$entry) {
        $entry['request_key'] = (string) Str::uuid();
        $entry['context']['metadata']['id'] = 'fictional-board-event-'.$i;
        $entry['context']['metadata']['entity'] = $i === 0 ? 'board' : 'pulse';
        $entry['context']['review_flags'][] = 'board_observed_no_selected_item_match';
        $entry['context']['evidence'] = ['provider_matches' => [], 'interpreted_references' => []];
    }
    unset($entry);
    $boardEntries = $overlap ? [$f['contexts'][0], ...$unmatched] : $unmatched;
    $index = $overlap ? 1 : 0;
    $f['manifest']['shards'][$index] = [...$f['manifest']['shards'][0], 'file' => 'activity-3333333333333333.json', 'item_id' => null,
        'selector_kind' => 'board', 'selector_evidence' => ['kind' => 'board-census', 'report_sha256' => str_repeat('9', 64), 'metadata_sha256' => maiBoardMetadataHash($boardEntries)],
        'event_keys' => array_map(fn ($entry) => MondayActivityCatalog::key('2200', $entry['context']['metadata']['id']), $boardEntries),
        'request_keys' => array_column($boardEntries, 'request_key')];
    $f['manifest']['total'] = $overlap ? 2 : $count;
    maiWriteBoardPage($f, $index, $boardEntries);
    maiWriteCatalog($f);
    $boardRows = array_map(fn ($entry) => [...$entry['context']['metadata'], 'data' => $f['payload']['data']], $boardEntries);
    $client = new class($overlap ? $f['rows'] : $boardRows, $overlap ? 'item' : 'board')
    {
        public int $calls = 0;

        public ?Closure $during = null;

        public function __construct(public array $rows, public string $selectorKind) {}

        public function query(string $query, array $variables, int $limit): array
        {
            $expected = ['boards' => ['2200'], 'from' => '2025-01-01T00:00:00Z', 'to' => '2026-01-01T00:00:00Z', 'page' => 1, 'limit' => 100];
            expect($query)->toContain('boards(ids:$boards,limit:1,state:all)', 'id event entity user_id created_at account_id data')
                ->and($limit)->toBe(1048576)->and(config('services.monday.token'))->toBe('fictional-not-a-source-token-123456');
            if ($this->selectorKind === 'board') {
                expect($query)->toContain('query BaseCrmVaultBoardActivityPage', 'activity_logs(from:$from,to:$to,page:$page,limit:$limit)')
                    ->not->toContain('item_ids', '$items')->and($variables)->toBe($expected);
            } else {
                expect($query)->toContain('query BaseCrmVaultActivityPage', 'activity_logs(item_ids:$items,from:$from,to:$to,page:$page,limit:$limit)')
                    ->and($variables)->toBe(['boards' => ['2200'], 'items' => ['2001'], ...array_diff_key($expected, ['boards' => true])]);
            }
            $this->calls++;
            if ($this->during !== null) {
                ($this->during)($this);
            }

            return ['ok' => true, 'data' => ['me' => ['account' => ['id' => '8800']], 'version' => ['value' => '2026-10'],
                'boards' => [['id' => '2200', 'activity_logs' => $this->rows]]]];
        }
    };
    app()->instance(ReadOnlyClient::class, $client);

    return [...$f, 'client' => $client, 'board_entries' => $boardEntries, 'board_rows' => $boardRows, 'unmatched_entries' => $unmatched];
}

it('activity Board selector retains genuine empty-match originals without a fake Item or client association', function () {
    $f = maiBoardFixture($this);
    $before = [Lead::count(), Contact::count(), Company::count(), Activity::count(), UnlockGrant::sole()->getAttributes()];
    $key = (string) Str::uuid();
    $result = app(MondayActivityImport::class)->next(maiRequest($f, $key));
    expect($result)->toMatchArray(['state' => 'verified', 'total' => 2, 'accepted' => 2, 'blocked' => 0, 'pending' => 0, 'accepted_in_request' => 2])
        ->and($f['client']->calls)->toBe(2)->and(Item::count())->toBe(2)->and(Access::items($f['user'])->count())->toBe(0);
    foreach ($f['unmatched_entries'] as $entry) {
        $read = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $entry['context']);
        expect($read['context'])->toBe($entry['context'])->and($read['originals'])->toBe(['metadata' => $entry['context']['metadata'], 'data' => $f['payload']['data']])
            ->and($read['context']['evidence'])->toBe(['provider_matches' => [], 'interpreted_references' => []]);
    }
    foreach (Item::all() as $item) {
        expect($item->contact_id)->toBeNull()->and($item->company_id)->toBe($f['company']->id)->and($item->level)->toBe(1)
            ->and($item->encrypted_payload)->not->toContain('FICTIONAL-SECRET-EVENT', '12345678901234567890');
    }
    expect(app(MondayActivityImport::class)->next(maiRequest($f, $key)))->toMatchArray(['replayed' => true, 'accepted' => 2]);
    expect($f['client']->calls)->toBe(2)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(2)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(2)
        ->and([Lead::count(), Contact::count(), Company::count(), Activity::count(), UnlockGrant::sole()->getAttributes()])->toBe($before);
    expect(app(SourceEventReviews::class)->listing($f['request'])['items'])->toHaveCount(2);
});

it('activity Board selector reuses the exact item-matched original and retains only its new unmatched event', function () {
    $f = maiBoardFixture($this, true);
    $import = app(MondayActivityImport::class);
    expect($import->next(maiRequest($f, (string) Str::uuid())))->toMatchArray(['accepted' => 1, 'pending' => 1]);
    $mapping = Mapping::where('entity_type', 'activity-event')->sole();
    $receipt = Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->sole();
    $original = Item::findOrFail($mapping->target_id);
    $before = [$mapping->getAttributes(), $receipt->getAttributes(), $original->encrypted_payload, UnlockGrant::sole()->getAttributes(), Lead::count(), Activity::count()];
    expect($f['board_entries'][0])->toBe($f['contexts'][0]);
    $f['client']->selectorKind = 'board';
    $f['client']->rows = $f['board_rows'];
    $key = (string) Str::uuid();
    expect($import->next(maiRequest($f, $key)))->toMatchArray(['state' => 'verified', 'accepted' => 2, 'pending' => 0, 'accepted_in_request' => 2]);
    expect(Item::count())->toBe(2)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(2)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(2)->and($f['client']->calls)->toBe(4)
        ->and([$mapping->fresh()->getAttributes(), $receipt->fresh()->getAttributes(), $original->fresh()->encrypted_payload,
            UnlockGrant::sole()->getAttributes(), Lead::count(), Activity::count()])->toBe($before);
    expect($import->next(maiRequest($f, $key)))->toMatchArray(['replayed' => true, 'accepted' => 2]);
    expect($f['client']->calls)->toBe(4)->and(Item::count())->toBe(2);
    $shared = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['contexts'][0]['context']);
    expect($shared['context'])->toBe($f['contexts'][0]['context'])->and($shared['originals']['data'])->toBe($f['payload']['data']);
});

it('activity Board selector rejects stable changed overlap bytes before writing a new unmatched original', function () {
    $f = maiBoardFixture($this, true);
    $import = app(MondayActivityImport::class);
    $import->next(maiRequest($f, (string) Str::uuid()));
    $receipt = Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->sole();
    $item = Item::sole();
    $before = [$receipt->getAttributes(), $item->encrypted_payload, UnlockGrant::sole()->getAttributes()];
    $f['client']->selectorKind = 'board';
    $f['client']->rows = $f['board_rows'];
    // Both Board reads agree with one another; the historical accepted scalar still wins.
    $f['client']->rows[0]['data'] = 'Fictional changed complete scalar in both Board passes';
    $result = $import->next(maiRequest($f, (string) Str::uuid()));
    expect($result)->toMatchArray(['state' => 'review_required', 'accepted' => 1, 'blocked' => 1, 'pending' => 0, 'blocked_reason' => 'source_changed'])
        ->and(Item::count())->toBe(1)->and($f['client']->calls)->toBe(4)
        ->and(Mapping::where('entity_type', 'activity-event')->where('entity_id', 'fictional-board-event-0')->exists())->toBeFalse()
        ->and([$receipt->fresh()->getAttributes(), $item->fresh()->encrypted_payload, UnlockGrant::sole()->getAttributes()])->toBe($before);
    $read = app(SourceEvents::class)->entry($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['contexts'][0]['context']);
    expect($read['originals']['data'])->toBe($f['payload']['data']);
});

it('activity Board selector keeps the45second reserve before its unfiltered request', function () {
    $f = maiBoardFixture($this, count: 1);
    $this->travelTo(UnlockGrant::sole()->expires_at->subSeconds(45));
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow(HttpException::class);
    expect($f['client']->calls)->toBe(0)->and(Item::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('activity Board selector refuses late Company Gates or original-grant expiry after both source reads', function (string $change) {
    $f = maiBoardFixture($this, count: 1);
    $denyCompany = false;
    Gate::before(function ($user, $ability, $arguments) use (&$denyCompany, $f) {
        return $denyCompany && $ability === 'view' && ($arguments[0] ?? null) instanceof Company && $arguments[0]->id === $f['company']->id ? false : null;
    });
    $expiry = UnlockGrant::sole()->expires_at;
    $f['client']->during = function ($client) use ($change, $expiry, &$denyCompany) {
        if ($client->calls === 2) {
            if ($change === 'company') {
                $denyCompany = true;
            } else {
                $this->travelTo($expiry);
            }
        }
    };
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))
        ->toThrow($change === 'company' ? AuthorizationException::class : HttpException::class);
    expect($f['client']->calls)->toBe(2)->and(Item::count())->toBe(0)
        ->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(0);
})->with(['company', 'grant']);

it('activity Board selector refuses forged selector evidence before any source request', function (string $change) {
    $f = maiBoardFixture($this, count: 1);
    if ($change === 'kind') {
        $f['manifest']['shards'][0]['selector_kind'] = 'all-items';
    } elseif ($change === 'nonnull item') {
        $f['manifest']['shards'][0]['item_id'] = '2001';
    } elseif ($change === 'extra evidence') {
        $f['manifest']['shards'][0]['selector_evidence']['item_id'] = '2001';
    } elseif ($change === 'metadata digest') {
        $f['manifest']['shards'][0]['selector_evidence']['metadata_sha256'] = str_repeat('0', 64);
    } elseif ($change === 'null item selector') {
        $f['manifest']['shards'][0]['selector_kind'] = 'item';
        $f['manifest']['shards'][0]['selector_evidence'] = null;
    } elseif ($change === 'Board ID as item selector') {
        $f['manifest']['shards'][0]['selector_kind'] = 'item';
        $f['manifest']['shards'][0]['item_id'] = '2200';
        $f['manifest']['shards'][0]['selector_evidence'] = null;
    } elseif ($change === 'missing unmatched flag') {
        $entries = $f['board_entries'];
        $entries[0]['context']['review_flags'] = array_values(array_diff($entries[0]['context']['review_flags'], ['board_observed_no_selected_item_match']));
        maiWriteBoardPage($f, 0, $entries);
    } else {
        $f['manifest']['version'] = 1;
    }
    maiWriteCatalog($f);
    $exception = in_array($change, ['extra evidence', 'null item selector', 'v1 extra selector fields'], true) ? ValidationException::class : HttpException::class;
    expect(fn () => app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid())))->toThrow($exception);
    expect($f['client']->calls)->toBe(0)->and(Item::count())->toBe(0)
        ->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0)
        ->and(Operation::where('result_target_type', SourceEvents::TARGET_TYPE)->count())->toBe(0);
})->with(['kind', 'nonnull item', 'extra evidence', 'metadata digest', 'null item selector', 'Board ID as item selector', 'missing unmatched flag', 'v1 extra selector fields']);

it('counts accepted activity metadata in bounded chunks and still rejects a changed verified note', function () {
    $this->freezeTime();
    $f = maiFixture($this, 501);
    $template = $f['manifest']['shards'][0];
    $f['manifest']['shards'] = [];
    foreach (array_chunk($f['contexts'], 100) as $index => $entries) {
        $f['manifest']['shards'][$index] = [...$template, 'file' => sprintf('activity-%016x.json', $index + 2), 'page' => $index + 1,
            'event_keys' => array_map(fn ($entry) => MondayActivityCatalog::key('2200', $entry['context']['metadata']['id']), $entries),
            'request_keys' => array_column($entries, 'request_key')];
        maiWriteBoardPage($f, $index, $entries);
    }
    maiWriteCatalog($f);
    foreach ($f['contexts'] as $entry) {
        $retained = app(SourceEvents::class)->preserve($f['request'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'],
            $entry['request_key'], $entry['context'], ['metadata' => $entry['context']['metadata'], 'data' => $f['payload']['data']]);
        expect($retained['state'])->toBe('verified');
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    $status = app(MondayActivityImport::class)->status($f['request']);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect($status)->toMatchArray(['total' => 501, 'accepted' => 501, 'pending' => 0])
        ->and(count(array_filter($queries, fn ($sql) => str_contains($sql, 'current_database()'))))->toBeLessThan(40)
        ->and(array_filter($queries, fn ($sql) => str_contains($sql, 'from "crm_import_operations"')))->toHaveCount(2)
        ->and(array_filter($queries, fn ($sql) => str_contains($sql, 'from "vault_items"') && (str_contains($sql, 'encrypted_payload') || str_starts_with($sql, 'select *'))))->toBeEmpty()
        ->and($f['client']->calls)->toBe(0);
    Http::assertNothingSent();
    DB::table('vault_items')->where('id', $retained['item_id'])->update(['version' => 2]);
    try {
        app(MondayActivityImport::class)->status($f['request']);
        $this->fail('Changed accepted Note metadata was counted.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(409);
    }
    DB::table('vault_items')->where('id', $retained['item_id'])->update(['version' => 1]);
    // Simulate a damaged database constraint: duplicate canonical receipts must still fail across chunks.
    $duplicate = (array) DB::table('crm_import_operations')->where('batch_id', $f['batch']['id'])->where('result_target_type', SourceEvents::TARGET_TYPE)->orderBy('id')->first();
    unset($duplicate['id']);
    DB::statement('ALTER TABLE crm_import_operations DROP CONSTRAINT crm_import_operations_batch_id_request_key_unique');
    DB::table('crm_import_operations')->insert($duplicate);
    try {
        app(MondayActivityImport::class)->status($f['request']);
        $this->fail('A duplicate canonical receipt in a later chunk was counted.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(409);
    }
});

it('rejects a saved activity frontier that disagrees with canonical accepted notes', function (string $change) {
    $f = maiFixture($this, 1);
    app(MondayActivityImport::class)->next(maiRequest($f, (string) Str::uuid()));
    $path = $f['directory'].'/activity-progress-'.config('vault.monday_activity_catalog_sha256').'.json';
    $state = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    $key = $f['manifest']['shards'][0]['event_keys'][0];
    if ($change === 'missing native') {
        DB::table('crm_import_operations')->where('id', $state['events'][$key]['receipt_id'])->update(['result_target_type' => 'core.company']);
    } elseif ($change === 'receipt') {
        $state['events'][$key]['receipt_id'] += 100000;
    } elseif ($change === 'item') {
        $state['events'][$key]['item_id'] = (string) Str::uuid();
    } else {
        $state['events'][$key] = ['state' => 'blocked', 'receipt_id' => null, 'item_id' => null, 'reason' => 'conflict'];
    }
    file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
    try {
        app(MondayActivityImport::class)->status($f['request']);
        $this->fail('A contradictory recovery frontier was accepted.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(409)->and($f['client']->calls)->toBe(2);
    }
})->with(['missing native', 'receipt', 'item', 'blocked']);
