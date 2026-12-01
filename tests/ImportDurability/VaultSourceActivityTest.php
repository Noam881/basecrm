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
use Awove\Vault\Imports\SourceEventPolicy;
use Awove\Vault\Imports\SourceEvents;
use Awove\Vault\Imports\SourceEventSources;
use Awove\Vault\Models\Item;
use Awove\Vault\Models\UnlockGrant;
use Awove\Vault\Notifications\EmailChallenge;
use Awove\Vault\Records;
use Awove\Vault\Riddle;
use Awove\Vault\Rotation;
use Awove\Vault\Unlocks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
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

        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, array $context): void
        {
            abort_unless($batch->source_account === '8800' && $identity->id === $this->identityId && $board->id === $this->boardId && $board->board_id === '2200'
                && $board->target_id === (string) $this->companyId && $identity->target_id === (string) $this->companyId && $context['role'] === 'vault-review', 403);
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
