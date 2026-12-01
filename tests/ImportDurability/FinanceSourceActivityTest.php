<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Core\Imports\SourceActivityIdentity;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Installation;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Lead;
use Awove\Core\Models\Task;
use Awove\Core\Services\Identities;
use Awove\Core\Services\Leads;
use Awove\Finance\History\Entry;
use Awove\Finance\History\Record;
use Awove\Finance\History\Records;
use Awove\Finance\History\SourceEventPolicy;
use Awove\Finance\History\SourceEvents;
use Awove\Finance\History\SourceEventSources;
use Awove\Finance\Models\LedgerRecord;
use Awove\Finance\Models\Payment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);
beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')->and(DB::transactionLevel())->toBe(0);
    $this->withoutVite();
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    $manifest = Installation::manifest();
    $manifest['modules'] = ['finance'];
    $manifest['capabilities']['finance:history'] = true;
    $path = tempnam(sys_get_temp_dir(), 'fictional-finance-event-');
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
});
afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
    @unlink(config('core.manifest'));
});

function financeEventMapping(array $f, array $source, string $type, int $id): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source,
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', json_encode($source)), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key,
        ['state' => 'verified', 'target_type' => $type, 'target_id' => (string) $id, 'result_fingerprint' => hash('sha256', 'fictional-context-'.$id)]);

    return $r['mapping_id'];
}

function financeEventFixture(bool $register = true): array
{
    $user = User::factory()->create(['name' => 'Yael Cohen', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage', 'identities.view.all', 'leads.view.all', 'leads.edit.all', 'finance.history.view.all', 'finance.history.view.own', 'finance.history.import']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Rimon Office']);
    $contact = app(Identities::class)->create($user, 'contacts', ['name' => 'Noa Levi', 'company_id' => $company->id]);
    $lead = app(Leads::class)->create($user, ['title' => 'Fictional enquiry', 'contact_id' => $contact->id, 'company_id' => $company->id,
        'owner_id' => $user->id, 'status_id' => 'new', 'priority' => 'normal', 'source' => 'Unknown']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-finance-events', 'source_account' => '8800',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'contact', 'lead', 'ledger', 'boundary', 'batch');
    $f['identity_map'] = financeEventMapping($f, ['board_id' => 'account', 'entity_type' => 'account', 'entity_id' => '8800', 'target_role' => 'internal-company', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['board_map'] = financeEventMapping($f, ['board_id' => '2200', 'entity_type' => 'board', 'entity_id' => '2200', 'target_role' => 'internal-board-context', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['member_map'] = financeEventMapping($f, ['board_id' => '2200', 'entity_type' => 'item', 'entity_id' => '2001', 'target_role' => 'primary-lead', 'relation_key' => 'primary'], 'core.lead', $lead->id);
    $metadata = ['id' => 'event-fixture', 'event' => 'unknown_event_code', 'entity' => 'pulse', 'user_id' => '-4', 'created_at' => '17642670111234567', 'account_id' => '8800'];
    $f['payload'] = ['metadata' => $metadata, 'data' => "  opaque source\0 string\n{\"amount\":12345678901234567890.1234500,\"escape\":\"\\u05d0\"}  "];
    $f['context'] = ['role' => 'financial-review', 'revision' => 1, 'whole_owner' => 'unknown', 'review_flags' => ['source_activity_review_required'], 'metadata' => $metadata,
        'evidence' => ['provider_matches' => [['board_id' => '2200', 'item_id' => '2001', 'mapping_id' => $f['member_map'],
            'evidence' => [['report_sha256' => str_repeat('d', 64), 'selector_index' => 0, 'page' => 1]]]], 'interpreted_references' => []]];
    $f['key'] = (string) Str::uuid();
    $f['policy'] = new class($f['identity_map'], $f['board_map'], $company->id) implements SourceEventPolicy
    {
        public ?Closure $afterPayload = null;

        public int $rawReads = 0;

        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, array $context): void
        {
            abort_unless($batch->source_account === '8800' && $board->entity_type === 'board' && $board->entity_id === '2200'
                && $identity->id === $this->identityId && $board->id === $this->boardId && $identity->target_id === (string) $this->companyId
                && $board->target_id === (string) $this->companyId && $context['role'] === 'financial-review', 403);
        }

        public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, array $context, SourceActivityOriginals $originals): void
        {
            $this->rawReads++;
            $this->authorize($actor, $batch, $identity, $board, $context);
            abort_unless(! str_contains($originals->data(), 'credential-signal'), 403);
            if ($this->afterPayload !== null) {
                ($this->afterPayload)();
            }
        }
    };
    if ($register) {
        app(SourceEventSources::class)->register('fixture-finance-events', 'financial-review', $f['policy']);
    }

    return $f;
}

function preserveFinanceEvent(array $f): array
{
    return app(SourceEvents::class)->preserve($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['board_map'], $f['key'], $f['context'], $f['payload']);
}

it('retains the exact opaque Financial event once without a charge or generic source-history exposure', function () {
    $f = financeEventFixture();
    $before = [Lead::count(), Activity::count(), Task::count()];
    $r = preserveFinanceEvent($f);
    $service = app(SourceEvents::class);
    $original = $service->entry($f['user'], $r['record_id']);
    expect($r['state'])->toBe('verified')->and($original['originals'])->toBe($f['payload'])->and($original['context']['evidence'])->toBe($f['context']['evidence'])
        ->and(Record::sole()->kind)->toBe('reference')->and(Record::sole()->placement)->toBe('unresolved')
        ->and(Entry::sole()->entry_kind)->toBe('facts')->and(SourceActivityEnvelope::decode(Entry::sole()->payload['originals'])->data())->toBe($f['payload']['data'])
        ->and([Lead::count(), Activity::count(), Task::count()])->toBe($before)->and(Payment::count())->toBe(0)->and(LedgerRecord::count())->toBe(0)
        ->and(app(Records::class)->query($f['user'])->count())->toBe(0)->and(Entry::sole()->toArray())->not->toHaveKey('payload');
    expect(fn () => app(Records::class)->entry($f['user'], $r['record_id'], Entry::sole()->id))->toThrow(ModelNotFoundException::class);
    expect(preserveFinanceEvent($f)['record_id'])->toBe($r['record_id']);
    $f['key'] = (string) Str::uuid();
    expect(preserveFinanceEvent($f)['record_id'])->toBe($r['record_id']);
    $old = Batch::findOrFail($f['batch']['id']);
    $f['batch'] = $f['ledger']->start($f['user'], $f['boundary'], ['batch_key' => (string) Str::uuid(), ...$old->only(['provider', 'source_account', 'mapping_revision', 'code_revision', 'plan_revision'])]);
    $f['key'] = (string) Str::uuid();
    expect(preserveFinanceEvent($f)['record_id'])->toBe($r['record_id'])->and(Record::count())->toBe(1)->and(Entry::count())->toBe(1);
});

it('requires explicit Financial custody and rejects another module or credential original before a native write', function () {
    $f = financeEventFixture(false);
    expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    app(SourceEventSources::class)->register('fixture-finance-events', 'financial-review', $f['policy']);
    $f['context']['whole_owner'] = 'marketing';
    expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    expect($f['policy']->rawReads)->toBe(0);
    $f['context']['whole_owner'] = 'unknown';
    $f['payload']['data'] = 'credential-signal';
    expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    expect(Record::count())->toBe(0)->and(Entry::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('keeps canonical Core custody untouched before reading any retained original', function () {
    $f = financeEventFixture();
    $identity = SourceActivityIdentity::from(['boundary' => $f['boundary'], 'provider' => 'fixture-finance-events', 'source_account' => '8800', 'board_id' => '2200', 'event_id' => 'event-fixture', 'revision' => 1]);
    $key = (string) Str::uuid();
    $r = app(SourceActivityLedger::class)->claim($f['user'], $f['boundary'], $f['batch']['id'], $identity, 'core.document', ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('e', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key, ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => '9001', 'result_fingerprint' => str_repeat('f', 64)]);
    $count = Operation::count();
    expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    expect($f['policy']->rawReads)->toBe(0)->and(Record::count())->toBe(0)->and(Operation::count())->toBe($count)->and(Mapping::findOrFail($r['mapping_id'])->state)->toBe('verified');
});

it('conflicts changed exact originals and memberships without cloning a Financial event', function () {
    $f = financeEventFixture();
    $r = preserveFinanceEvent($f);
    $original = Entry::sole()->payload;
    $f['payload']['data'] .= ' changed';
    expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    $f['key'] = (string) Str::uuid();
    $f['context']['evidence']['interpreted_references'][] = ['board_id' => '2200', 'entity_type' => 'item', 'source_id' => 'unresolved', 'mapping_id' => null, 'state' => 'unresolved'];
    expect(preserveFinanceEvent($f)['state'])->toBe('conflict')->and(Record::count())->toBe(1)->and(Entry::sole()->payload)->toBe($original);
    expect(fn () => app(SourceEvents::class)->entry($f['user'], $r['record_id']))->toThrow(HttpException::class);
    expect(app(Records::class)->query($f['user'])->count())->toBe(0);
});

it('rechecks Financial authority when a previously built export starts streaming', function () {
    $f = financeEventFixture();
    $r = preserveFinanceEvent($f);
    $response = app(SourceEvents::class)->export($f['user'], $r['record_id']);
    $f['user']->revokePermissionTo('finance.history.view.all');
    ob_start();
    $failed = false;
    try {
        $response->sendContent();
    } catch (StreamedResponseException $e) {
        $failed = $e->getInnerException() instanceof HttpException && $e->getInnerException()->getStatusCode() === 403;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($failed)->toBeTrue()->and($bytes)->toBe('');
    $f['user']->givePermissionTo('finance.history.view.all');
    $f['user']->revokePermissionTo('imports.manage');
    expect(fn () => app(SourceEvents::class)->entry($f['user'], $r['record_id']))->toThrow(HttpException::class);
});

it('rechecks all current native associations after the raw Financial policy', function () {
    $f = financeEventFixture();
    $r = preserveFinanceEvent($f);
    $other = app(Identities::class)->create($f['user'], 'contacts', ['name' => 'Tamar Shalev']);
    $f['policy']->afterPayload = fn () => Lead::whereKey($f['lead']->id)->update(['contact_id' => $other->id]);
    expect(fn () => app(SourceEvents::class)->entry($f['user'], $r['record_id']))->toThrow(HttpException::class, 'Financial activity references changed.');
});

it('rechecks canonical custody after raw policy and emits no bytes after a late conflict', function () {
    $f = financeEventFixture();
    $r = preserveFinanceEvent($f);
    $response = app(SourceEvents::class)->export($f['user'], $r['record_id']);
    $f['policy']->afterPayload = fn () => Mapping::whereKey($r['receipt']['mapping_id'])->update(['state' => 'conflict']);
    ob_start();
    $failed = false;
    try {
        $response->sendContent();
    } catch (StreamedResponseException $error) {
        $inner = $error->getInnerException();
        $failed = $inner instanceof HttpException && $inner->getStatusCode() === 409;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($failed)->toBeTrue()->and($bytes)->toBe('')->and(Record::count())->toBe(1)->and(Entry::count())->toBe(1);
});

it('rolls back late reference changes with the root, provenance and canonical receipt atomically', function () {
    $f = financeEventFixture();
    $other = app(Identities::class)->create($f['user'], 'contacts', ['name' => 'Shira Erez']);
    $dispatcher = Entry::getEventDispatcher();
    Entry::setEventDispatcher(clone $dispatcher);
    Entry::created(fn () => Lead::whereKey($f['lead']->id)->update(['contact_id' => $other->id]));
    try {
        expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    } finally {
        Entry::setEventDispatcher($dispatcher);
    }
    expect(Record::count())->toBe(0)->and(Entry::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0)->and(Lead::findOrFail($f['lead']->id)->contact_id)->toBe($f['contact']->id);
});

it('retains one committed Financial artifact after a lost acknowledgement and safely replays the same request', function () {
    $f = financeEventFixture();
    Event::listen(TransactionCommitted::class, function ($event) {
        if ($event->connection->transactionLevel() === 0 && Record::count() === 1) {
            throw new RuntimeException('Fictional lost acknowledgement');
        }
    });
    try {
        expect(fn () => preserveFinanceEvent($f))->toThrow(RuntimeException::class, 'Financial activity original could not be retained or read safely.');
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect(Record::count())->toBe(1)->and(Entry::count())->toBe(1)->and(Operation::where('result_target_type', 'finance.history-record')->sole()->state)->toBe('verified');
    expect(preserveFinanceEvent($f)['state'])->toBe('verified')->and(Record::count())->toBe(1)->and(Entry::count())->toBe(1);
});

it('refuses caller-owned transactions and an expired reservation without creating financial facts', function () {
    $f = financeEventFixture();
    DB::beginTransaction();
    try {
        expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    } finally {
        DB::rollBack();
    }
    $dispatcher = Operation::getEventDispatcher();
    Operation::setEventDispatcher(clone $dispatcher);
    Operation::created(function ($op) {
        DB::table('crm_import_operations')->where('id', $op->id)->update(['reservation_expires_at' => now()->subMinute()]);
    });
    try {
        expect(fn () => preserveFinanceEvent($f))->toThrow(HttpException::class);
    } finally {
        Operation::setEventDispatcher($dispatcher);
    }
    expect(Record::count())->toBe(0)->and(Entry::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});
