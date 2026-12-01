<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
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
    config(['core.manifest' => $this->vsaManifest, 'core.installation' => 'fictional-source-activity', 'vault.auth_mode' => 'email_riddle',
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

function vsaFixture(bool $register = true): array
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
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-vault-event', 'source_account' => '8800',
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
