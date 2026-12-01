<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentImporter;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\DocumentSources;
use Awove\Core\Imports\DocumentTransfer;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\SourceActivityIdentity;
use Awove\Core\Imports\SourceActivityLedger;
use Awove\Core\Imports\SourceActivityOriginals;
use Awove\Core\Imports\SourceActivitySourcePolicy;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Document;
use Awove\Core\Models\Lead;
use Awove\Core\Services\Documents;
use Awove\Core\Services\Identities;
use Awove\Core\Services\Leads;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')
        ->and(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test')
        ->and(DB::transactionLevel())->toBe(0);
    $this->withoutVite();
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

function activityMapping(array $f, array $source, string $type, int $id): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source,
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', json_encode($source)), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key,
        ['state' => 'verified', 'target_type' => $type, 'target_id' => (string) $id, 'result_fingerprint' => hash('sha256', 'fictional-context-'.$id)]);

    return $r['mapping_id'];
}

function sourceActivityFixture(bool $register = true): array
{
    $user = User::factory()->create(['name' => 'Yael Cohen', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage', 'identities.view.all', 'leads.view.all', 'leads.edit.all']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Rimon Office']);
    $contact = app(Identities::class)->create($user, 'contacts', ['name' => 'Noa Levi', 'company_id' => $company->id]);
    $lead = app(Leads::class)->create($user, ['title' => 'Fictional enquiry', 'contact_id' => $contact->id, 'company_id' => $company->id,
        'owner_id' => $user->id, 'status_id' => 'new', 'priority' => 'normal', 'source' => 'Unknown']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-activity', 'source_account' => '8800',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'contact', 'lead', 'ledger', 'boundary', 'batch');
    $f['identity_map'] = activityMapping($f, ['board_id' => 'account', 'entity_type' => 'account', 'entity_id' => '8800', 'target_role' => 'internal-company', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['board_map'] = activityMapping($f, ['board_id' => '2200', 'entity_type' => 'board', 'entity_id' => '2200', 'target_role' => 'internal-board-context', 'relation_key' => 'primary'], 'core.company', $company->id);
    $f['member_map'] = activityMapping($f, ['board_id' => '2200', 'entity_type' => 'item', 'entity_id' => '2001', 'target_role' => 'primary-lead', 'relation_key' => 'primary'], 'core.lead', $lead->id);
    $metadata = ['id' => 'event-fixture', 'event' => 'unknown_event_code', 'entity' => 'pulse', 'user_id' => '-4', 'created_at' => '17642670111234567', 'account_id' => '8800'];
    $f['payload'] = ['metadata' => $metadata, 'data' => "  opaque source\0 string\n{\"amount\":12345678901234567890.1234500,\"escape\":\"\\u05d0\"}  "];
    $f['source'] = ['role' => 'source-review', 'entity_type' => 'activity-event', 'source_id' => $metadata['id'], 'source_parent_id' => '2200', 'source_board_mapping_id' => $f['board_map'],
        'kind' => 'generated-source-activity', 'access_scope' => 'import-review', 'review_flags' => ['source_activity_review_required'], 'activity_revision' => 1, 'metadata' => $metadata,
        'evidence' => ['provider_matches' => [['board_id' => '2200', 'item_id' => '2001', 'mapping_id' => $f['member_map'],
            'evidence' => [['report_sha256' => str_repeat('d', 64), 'selector_index' => 0, 'page' => 1]]]], 'interpreted_references' => []]];
    $f['key'] = (string) Str::uuid();
    $f['policy'] = new class($f['identity_map'], $f['board_map'], $company->id) implements SourceActivitySourcePolicy
    {
        public ?Closure $afterPayload = null;

        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source): void
        {
            abort_unless($batch->source_account === '8800' && $sourceBoard->entity_type === 'board' && $sourceBoard->entity_id === '2200'
                && $identity->id === $this->identityId && $sourceBoard->id === $this->boardId && $identity->target_id === (string) $this->companyId
                && $sourceBoard->target_id === (string) $this->companyId && $source->data['role'] === 'source-review', 403);
        }

        public function authorizeActivity($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, SourceActivityOriginals $originals): void
        {
            $this->authorize($actor, $batch, $identity, $sourceBoard, $source);
            abort_unless($originals->metadata()['id'] === 'event-fixture' && ! str_contains($originals->data(), 'credential-signal'), 403);
            if ($this->afterPayload !== null) {
                ($this->afterPayload)();
            }
        }
    };
    if ($register) {
        app(DocumentSources::class)->register('fixture-activity', 'source-review', $f['policy']);
    }

    return $f;
}

function retainSourceActivity(array $f): array
{
    return app(DocumentImporter::class)->importSourceActivity($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['key'], $f['source'], $f['payload']);
}

it('retains the full opaque original once with canonical metadata and no fabricated action', function () {
    $f = sourceActivityFixture();
    $before = [Lead::count(), Activity::count()];
    $r = retainSourceActivity($f);
    $doc = Document::findOrFail($r['document_id']);
    $bytes = Storage::disk('local')->get($doc->private_path);
    $export = json_decode(substr($bytes, strlen(SourceActivityOriginals::EXPORT_HEADER)), true, 64, JSON_THROW_ON_ERROR);
    $map = Mapping::findOrFail($r['receipt']['mapping_id']);
    expect($export['originals'])->toBe($f['payload'])->and($export['source']['evidence'])->toBe($f['source']['evidence'])
        ->and([$map->entity_type, $map->entity_id, $map->target_role, $map->relation_key])->toBe(['activity-event', 'event-fixture', 'source-activity', 'canonical'])
        ->and([Lead::count(), Activity::count()])->toBe($before)->and($r['receipt']['state'])->toBe('verified')
        ->and(DocumentTransfer::sole()->state)->toBe('committed')->and($doc->contact_id)->toBeNull()->and($doc->company_id)->toBe($f['company']->id)
        ->and(DocumentTransfer::sole()->source_metadata)->not->toHaveKey('data');
    $again = retainSourceActivity($f);
    $f['key'] = (string) Str::uuid();
    $alias = retainSourceActivity($f);
    expect($again['document_id'])->toBe($doc->id)->and($alias['document_id'])->toBe($doc->id)->and(Document::count())->toBe(1)
        ->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(1);
    $metadata = app(DocumentImporter::class)->sourceMetadata($f['user'], $doc);
    expect($metadata['source_timestamp_ticks'])->toBe('17642670111234567')->and($metadata['author']['source_id'])->toBe('-4')
        ->and($metadata['context'])->toBeNull()->and($metadata['access_scope'])->toBe('import-review')
        ->and(json_encode($metadata))->not->toContain('opaque source', '12345678901234567890.1234500')
        ->and(json_encode($doc))->not->toContain('opaque source', 'source_metadata', 'private_path');
});

it('requires explicit activity custody and rejects credential material before a journal or artifact', function () {
    $f = sourceActivityFixture(false);
    expect(fn () => retainSourceActivity($f))->toThrow(HttpException::class);
    app(DocumentSources::class)->register('fixture-activity', 'source-review', $f['policy']);
    $f['payload']['data'] = 'credential-signal';
    expect(fn () => retainSourceActivity($f))->toThrow(HttpException::class);
    expect(Document::count())->toBe(0)->and(DocumentTransfer::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('honestly refuses an escaped generated export over its native byte budget without truncation', function () {
    $f = sourceActivityFixture();
    $f['payload']['data'] = str_repeat("\0", SourceActivityOriginals::MAX_DATA_BYTES);
    expect(SourceActivityOriginals::from($f['payload'])->data())->toBe($f['payload']['data']);
    expect(fn () => retainSourceActivity($f))->toThrow(HttpException::class);
    expect(Document::count())->toBe(0)->and(DocumentTransfer::count())->toBe(0)->and(Mapping::where('entity_type', 'activity-event')->count())->toBe(0);
});

it('does not clone changed originals or membership evidence under another request', function () {
    $f = sourceActivityFixture();
    retainSourceActivity($f);
    $f['key'] = (string) Str::uuid();
    $f['source']['evidence']['interpreted_references'][] = ['board_id' => '2200', 'entity_type' => 'item', 'source_id' => 'unresolved-fixture', 'mapping_id' => null, 'state' => 'unresolved'];
    $r = retainSourceActivity($f);
    expect($r['receipt']['state'])->toBe('conflict')->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
});

it('refuses another module canonical target using only metadata before Core original loading', function () {
    $f = sourceActivityFixture();
    $identity = SourceActivityIdentity::from(['boundary' => $f['boundary'], 'provider' => 'fixture-activity', 'source_account' => '8800', 'board_id' => '2200', 'event_id' => 'event-fixture', 'revision' => 1]);
    $key = (string) Str::uuid();
    $r = app(SourceActivityLedger::class)->claim($f['user'], $f['boundary'], $f['batch']['id'], $identity, 'finance.history-record',
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('e', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key, ['state' => 'verified', 'target_type' => 'finance.history-record', 'target_id' => '9001', 'result_fingerprint' => str_repeat('f', 64)]);
    $before = Operation::count();
    expect(fn () => retainSourceActivity($f))->toThrow(HttpException::class);
    expect(DocumentTransfer::count())->toBe(0)->and(Document::count())->toBe(0)->and(Operation::count())->toBe($before)
        ->and(Mapping::findOrFail($r['mapping_id'])->state)->toBe('verified');
});

it('requires current broad review and every interpreted native identity on list and delayed stream', function () {
    $f = sourceActivityFixture();
    $r = retainSourceActivity($f);
    $doc = Document::findOrFail($r['document_id']);
    $response = app(Documents::class)->download($f['user'], 'companies', $f['company']->id, $doc);
    $f['user']->revokePermissionTo('imports.manage');
    expect(app(Documents::class)->forIdentity($f['user'], 'companies', $f['company']->id)['documents'])->toBe([]);
    ob_start();
    try {
        $response->sendContent();
        $failed = false;
    } catch (StreamedResponseException $error) {
        $inner = $error->getInnerException();
        $failed = $inner instanceof HttpException && $inner->getStatusCode() === 403;
    } catch (HttpException $error) {
        $failed = $error->getStatusCode() === 403;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($failed)->toBeTrue()->and($bytes)->toBe('');
    $f['user']->givePermissionTo('imports.manage');
    $f['user']->revokePermissionTo('identities.view.all');
    expect(app(Documents::class)->forIdentity($f['user'], 'companies', $f['company']->id)['documents'])->toBe([]);
});

it('rolls back a late reference association change with the durable reserved path retained', function () {
    $f = sourceActivityFixture();
    $other = app(Identities::class)->create($f['user'], 'contacts', ['name' => 'Tamar Shalev']);
    $dispatcher = Document::getEventDispatcher();
    Document::setEventDispatcher(clone $dispatcher);
    Document::created(fn () => Lead::whereKey($f['lead']->id)->update(['contact_id' => $other->id]));
    try {
        expect(fn () => retainSourceActivity($f))->toThrow(HttpException::class);
    } finally {
        Document::setEventDispatcher($dispatcher);
    }
    expect(Document::count())->toBe(0)->and(DocumentTransfer::sole()->state)->toBe('reserved')
        ->and(Operation::findOrFail(DocumentTransfer::sole()->operation_id)->state)->toBe('claimed')
        ->and(Lead::findOrFail($f['lead']->id)->contact_id)->toBe($f['contact']->id);
});

it('rechecks direct Contact company associations after the protected raw read policy', function () {
    $f = sourceActivityFixture();
    $contactMap = activityMapping($f, ['board_id' => '2200', 'entity_type' => 'item', 'entity_id' => '2002', 'target_role' => 'primary-contact', 'relation_key' => 'primary'], 'core.contact', $f['contact']->id);
    $f['source']['evidence']['interpreted_references'][] = ['board_id' => '2200', 'entity_type' => 'item', 'source_id' => '2002', 'mapping_id' => $contactMap, 'state' => 'verified'];
    $r = retainSourceActivity($f);
    $other = app(Identities::class)->create($f['user'], 'companies', ['name' => 'Galil Office']);
    $f['policy']->afterPayload = fn () => Contact::whereKey($f['contact']->id)->update(['company_id' => $other->id]);
    expect(fn () => app(DocumentImporter::class)->authorizeRead($f['user'], Document::findOrFail($r['document_id'])))
        ->toThrow(HttpException::class, 'Source activity references changed.');
});

it('retains an acknowledged commit through replay after a lost acknowledgement', function () {
    $f = sourceActivityFixture();
    Event::listen(TransactionCommitted::class, function ($event) {
        if ($event->connection->transactionLevel() === 0 && Document::count() === 1) {
            throw new RuntimeException('fictional-lost-ack');
        }
    });
    try {
        expect(fn () => retainSourceActivity($f))->toThrow(RuntimeException::class);
    } finally {
        Event::forget(TransactionCommitted::class);
    }
    expect(Document::count())->toBe(1)->and(DocumentTransfer::sole()->state)->toBe('committed');
    $r = retainSourceActivity($f);
    expect($r['receipt']['state'])->toBe('verified')->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
});

it('rechecks a nested Contact company for a Lead-only provider match before releasing Core bytes', function () {
    $f = sourceActivityFixture();
    expect($f['source']['evidence']['provider_matches'])->toHaveCount(1)
        ->and($f['source']['evidence']['interpreted_references'])->toBe([]);
    $r = retainSourceActivity($f);
    $document = Document::findOrFail($r['document_id']);
    app(DocumentImporter::class)->authorizeRead($f['user'], $document);
    $response = app(Documents::class)->download($f['user'], 'companies', $f['company']->id, $document);
    $other = app(Identities::class)->create($f['user'], 'companies', ['name' => 'Galil Office']);
    $counts = [Document::count(), DocumentTransfer::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()];
    $f['policy']->afterPayload = fn () => Contact::whereKey($f['contact']->id)->update(['company_id' => $other->id]);
    $error = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (StreamedResponseException $caught) {
        $error = $caught->getInnerException();
    } finally {
        $bytes = ob_get_clean();
    }
    expect($bytes)->toBe('')->and($error)->toBeInstanceOf(HttpException::class)->and($error->getStatusCode())->toBe(409)
        ->and([Document::count(), DocumentTransfer::count(), Mapping::count(), Operation::count(), Activity::count(), Lead::count()])->toBe($counts)
        ->and($f['lead']->fresh()->contact_id)->toBe($f['contact']->id)->and($f['lead']->fresh()->company_id)->toBe($f['company']->id);
});
