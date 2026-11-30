<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityIdentity;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Installation;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Lead;
use Awove\Core\Services\Identities;
use Awove\Core\Services\Leads;
use Awove\Marketing\Imports\SourceActivities;
use Awove\Marketing\Imports\SourceActivityPolicy;
use Awove\Marketing\Imports\SourceActivitySources;
use Awove\Marketing\Models\Attribution;
use Awove\Marketing\Models\AttributionSnapshot;
use Awove\Marketing\Models\History;
use Illuminate\Database\Events\QueryExecuted;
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
    $m = Installation::manifest();
    $m['modules'] = ['marketing'];
    $m['capabilities']['sales'] = true;
    $path = tempnam(sys_get_temp_dir(), 'marketing-activity-fiction-');
    file_put_contents($path, json_encode($m));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    @unlink(config('core.manifest'));
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

function marketingActivityMap(array $f, array $source, string $type, int $id): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source,
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', json_encode($source)), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key,
        ['state' => 'verified', 'target_type' => $type, 'target_id' => (string) $id, 'result_fingerprint' => hash('sha256', 'fictional-'.$id)]);

    return $r['mapping_id'];
}

function marketingActivityFixture(bool $register = true): array
{
    $user = User::factory()->create(['name' => 'Yael Cohen', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage', 'identities.view.all', 'leads.view.all', 'leads.edit.all', 'marketing.attribution.view', 'marketing.attribution.edit']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Rimon Office']);
    $contact = app(Identities::class)->create($user, 'contacts', ['name' => 'Noa Levi', 'company_id' => $company->id]);
    $lead = app(Leads::class)->create($user, ['title' => 'Fictional enquiry', 'contact_id' => $contact->id, 'company_id' => $company->id,
        'owner_id' => $user->id, 'status_id' => 'new', 'priority' => 'normal', 'source' => 'Unknown']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-marketing-event', 'source_account' => '8800',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'contact', 'lead', 'ledger', 'boundary', 'batch');
    $f['identity'] = marketingActivityMap($f, ['board_id' => 'account', 'entity_type' => 'account', 'entity_id' => '8800', 'target_role' => 'internal-company', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['board'] = marketingActivityMap($f, ['board_id' => '2200', 'entity_type' => 'board', 'entity_id' => '2200', 'target_role' => 'internal-board-context', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['member'] = marketingActivityMap($f, ['board_id' => '2200', 'entity_type' => 'item', 'entity_id' => '2001', 'target_role' => 'primary-lead', 'relation_key' => 'primary'], 'core.lead', $lead->id);
    $metadata = ['id' => 'event-fixture', 'event' => 'change_column_value', 'entity' => 'pulse', 'user_id' => '-4', 'created_at' => '17642670111234567', 'account_id' => '8800'];
    $f['context'] = ['role' => 'marketing-event-review', 'revision' => 1, 'whole_owner' => 'unknown', 'review_flags' => ['source_activity_review_required'], 'metadata' => $metadata,
        'evidence' => ['provider_matches' => [['board_id' => '2200', 'item_id' => '2001', 'mapping_id' => $f['member'], 'evidence' => [['report_sha256' => str_repeat('d', 64), 'selector_index' => 0, 'page' => 1]]]], 'interpreted_references' => []]];
    $f['payload'] = ['metadata' => $metadata, 'data' => "  opaque source\0 string\n{\"amount\":12345678901234567890.1234500,\"escape\":\"\\u05d0\"}  "];
    $f['key'] = (string) Str::uuid();
    $f['policy'] = new class($f['identity'], $f['board'], $company->id) implements SourceActivityPolicy
    {
        public ?Closure $afterRaw = null;

        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $board, array $context, string $operation): void
        {
            abort_unless($batch->provider === 'fixture-marketing-event' && $batch->source_account === '8800' && $identity->id === $this->identityId && $board->id === $this->boardId
                && $board->entity_type === 'board' && $board->entity_id === '2200' && $identity->target_id === (string) $this->companyId
                && $board->target_id === (string) $this->companyId && $context['role'] === 'marketing-event-review', 403);
        }

        public function authorizeOriginal($actor, Batch $batch, Mapping $identity, Mapping $board, array $context, SourceActivityOriginals $originals, string $operation): void
        {
            $this->authorize($actor, $batch, $identity, $board, $context, $operation);
            abort_if(str_contains($originals->data(), 'credential-signal'), 403);
            if ($this->afterRaw !== null) {
                ($this->afterRaw)($operation);
            }
        }
    };
    if ($register) {
        app(SourceActivitySources::class)->register('fixture-marketing-event', 'marketing-event-review', $f['policy']);
    }

    return $f;
}

function retainMarketingActivity(array $f): array
{
    return app(SourceActivities::class)->preserve($f['user'], $f['boundary'], $f['batch']['id'], $f['identity'], $f['board'], $f['key'], $f['context'], $f['payload']);
}

it('retains the exact opaque Marketing activity without attribution or fabricated business records', function () {
    $f = marketingActivityFixture();
    $before = [Lead::count(), Activity::count(), Attribution::count(), AttributionSnapshot::count()];
    $r = retainMarketingActivity($f);
    $same = retainMarketingActivity($f);
    $f['key'] = (string) Str::uuid();
    $alias = retainMarketingActivity($f);
    expect([$same['history_id'], $alias['history_id']])->toBe([$r['history_id'], $r['history_id']])
        ->and(History::where('kind', 'source-activity')->count())->toBe(1)
        ->and([Lead::count(), Activity::count(), Attribution::count(), AttributionSnapshot::count()])->toBe($before);
    $original = app(SourceActivities::class)->entry($f['user'], $f['company']->id, $r['history_id']);
    expect($original['originals'])->toBe($f['payload'])->and($original['source']['whole_owner'])->toBe('unknown')
        ->and(Mapping::where('entity_type', 'activity-event')->sole()->only(['board_id', 'entity_type', 'target_role', 'relation_key']))
        ->toBe(['board_id' => '2200', 'entity_type' => 'activity-event', 'target_role' => 'source-activity', 'relation_key' => 'canonical'])
        ->and(json_encode(History::findOrFail($r['history_id'])))->not->toContain('details', 'envelope', 'opaque source');
    $this->actingAs($f['user'])->getJson('/marketing/companies/'.$f['company']->id.'/source-activities')->assertOk()
        ->assertJsonPath('entries.0.source_timestamp_ticks', '17642670111234567')->assertJsonMissingPath('entries.0.originals')->assertJsonMissingPath('entries.0.envelope');
});

it('requires explicit Marketing whole-original authority and correct module custody', function () {
    $f = marketingActivityFixture(false);
    expect(fn () => retainMarketingActivity($f))->toThrow(HttpException::class);
    app(SourceActivitySources::class)->register('fixture-marketing-event', 'marketing-event-review', $f['policy']);
    $bad = $f;
    $bad['payload']['data'] = 'credential-signal';
    expect(fn () => retainMarketingActivity($bad))->toThrow(HttpException::class);
    foreach (['finance', 'vault', 'mixed', 'core'] as $owner) {
        $bad = $f;
        $bad['context']['whole_owner'] = $owner;
        expect(fn () => retainMarketingActivity($bad))->toThrow(HttpException::class);
    }
    expect(History::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('checks canonical foreign custody before any Marketing original query', function () {
    $f = marketingActivityFixture();
    $identity = SourceActivityIdentity::from(['boundary' => $f['boundary'], 'provider' => 'fixture-marketing-event', 'source_account' => '8800', 'board_id' => '2200', 'event_id' => 'event-fixture', 'revision' => 1]);
    $key = (string) Str::uuid();
    $r = app(SourceActivityLedger::class)->claim($f['user'], $f['boundary'], $f['batch']['id'], $identity, 'core.document',
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('e', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key, ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => '9001', 'result_fingerprint' => str_repeat('f', 64)]);
    $queries = 0;
    Event::listen(QueryExecuted::class, function ($event) use (&$queries) {
        if (str_contains($event->sql, 'marketing_history')) {
            $queries++;
        }
    });
    try {
        expect(fn () => retainMarketingActivity($f))->toThrow(HttpException::class);
    } finally {
        Event::forget(QueryExecuted::class);
    }
    expect($queries)->toBe(0)->and(Mapping::findOrFail($r['mapping_id'])->state)->toBe('verified');
});

it('refuses changed originals rather than cloning them under a new request', function () {
    $f = marketingActivityFixture();
    retainMarketingActivity($f);
    $f['payload']['data'] .= 'changed';
    expect(fn () => retainMarketingActivity($f))->toThrow(HttpException::class);
    $f['key'] = (string) Str::uuid();
    expect(retainMarketingActivity($f)['state'])->toBe('conflict')->and(History::where('kind', 'source-activity')->count())->toBe(1);
});

it('rechecks current permissions at the delayed export boundary with zero bytes on revocation', function () {
    $f = marketingActivityFixture();
    $r = retainMarketingActivity($f);
    $response = app(SourceActivities::class)->download($f['user'], $f['company']->id, $r['history_id']);
    $f['user']->revokePermissionTo('imports.manage');
    ob_start();
    try {
        $response->sendContent();
        $refused = false;
    } catch (StreamedResponseException $error) {
        $inner = $error->getInnerException();
        $refused = $inner instanceof HttpException && $inner->getStatusCode() === 403;
    } catch (HttpException $error) {
        $refused = $error->getStatusCode() === 403;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($refused)->toBeTrue()->and($bytes)->toBe('')->and(fn () => app(SourceActivities::class)->page($f['user'], $f['company']->id))->toThrow(HttpException::class);
});

it('rechecks all native reference associations after the raw-purpose policy', function () {
    $f = marketingActivityFixture();
    $r = retainMarketingActivity($f);
    $other = app(Identities::class)->create($f['user'], 'contacts', ['name' => 'Tamar Shalev']);
    $f['policy']->afterRaw = fn () => Lead::whereKey($f['lead']->id)->update(['contact_id' => $other->id]);
    expect(fn () => app(SourceActivities::class)->entry($f['user'], $f['company']->id, $r['history_id']))->toThrow(HttpException::class);
});

it('rolls back late retained-payload tampering after the final receipt', function () {
    $f = marketingActivityFixture();
    $dispatcher = Operation::getEventDispatcher();
    Operation::setEventDispatcher(clone $dispatcher);
    Operation::updated(function ($op) {
        if ($op->state === 'verified' && $op->result_target_type === 'marketing.history') {
            $row = History::findOrFail((int) $op->result_target_id);
            $details = $row->details;
            $details['envelope']['data'] = base64_encode('changed fictional data');
            History::whereKey($row->id)->update(['details' => $details]);
        }
    });
    try {
        expect(fn () => retainMarketingActivity($f))->toThrow(HttpException::class);
    } finally {
        Operation::setEventDispatcher($dispatcher);
    }
    expect(History::where('kind', 'source-activity')->count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('replays a committed activity after a lost acknowledgement', function () {
    $f = marketingActivityFixture();
    Event::listen(TransactionCommitted::class, function ($event) {
        if ($event->connection->transactionLevel() === 0 && History::where('kind', 'source-activity')->count() === 1) {
            throw new RuntimeException('fictional-lost-ack');
        }
    });
    try {
        expect(fn () => retainMarketingActivity($f))->toThrow(RuntimeException::class);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect(retainMarketingActivity($f)['state'])->toBe('verified')->and(History::where('kind', 'source-activity')->count())->toBe(1);
});

it('sanitizes unexpected protected-reader policy failures without an original exception chain', function () {
    $f = marketingActivityFixture();
    $r = retainMarketingActivity($f);
    $sentinel = 'fictional-private-policy-detail';
    $f['policy']->afterRaw = static fn () => throw new RuntimeException($sentinel);
    foreach ([fn () => app(SourceActivities::class)->entry($f['user'], $f['company']->id, $r['history_id']),
        fn () => app(SourceActivities::class)->page($f['user'], $f['company']->id)] as $read) {
        try {
            $read();
            $this->fail('A private policy exception must refuse the read.');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('Marketing activity original could not be read safely.')
                ->and($error->getPrevious())->toBeNull()->and((string) $error)->not->toContain($sentinel);
        }
    }
});

it('refuses an outer transaction before claiming durable Marketing activity retention', function () {
    $f = marketingActivityFixture();
    DB::beginTransaction();
    try {
        expect(fn () => retainMarketingActivity($f))->toThrow(HttpException::class, 'Marketing activity retention requires a committed transaction boundary.');
    } finally {
        DB::rollBack();
    }
    expect(History::where('kind', 'source-activity')->count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});
