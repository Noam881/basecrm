<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\ExternalDocumentProvider;
use Awove\Core\Imports\ExternalDocumentProviders;
use Awove\Core\Imports\HttpsFileTransport;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Installation;
use Awove\Finance\History\Entry;
use Awove\Finance\History\Files\Attachment;
use Awove\Finance\History\Files\ExternalSourcePolicy;
use Awove\Finance\History\Files\Files;
use Awove\Finance\History\Files\Importer;
use Awove\Finance\History\Files\Source;
use Awove\Finance\History\Files\Sources;
use Awove\Finance\History\HistoryCapability;
use Awove\Finance\History\Import;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

// Real committed reservations are required. The private test launcher additionally owns the entire schema.
beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')->and(DB::transactionLevel())->toBe(0);
    expect(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    $this->withoutVite();
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    $manifest = Installation::manifest();
    $manifest['modules'] = ['finance'];
    $manifest['capabilities']['finance:history'] = true;
    $manifest['capabilities']['sales'] = true;
    $path = tempnam(sys_get_temp_dir(), 'finance-external-manifest-');
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    @unlink(config('core.manifest'));
    expect(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

class FinanceExternalFictionalTransport extends HttpsFileTransport
{
    public int $calls = 0;

    public ?Closure $during = null;

    public string $bytes = "%PDF-1.4\n% Fictional external financial reference.\n%%EOF";

    public function downloadUrl(#[SensitiveParameter] string $url, array $allowedHosts, int $maximumBytes, ?int $expectedBytes = null): string
    {
        expect($url)->toBe('https://documents.example.test/document/FICTIONAL?token=FICTIONAL_SECRET')
            ->and($allowedHosts)->toBe(['documents.example.test'])->and($maximumBytes)->toBe(104857600);
        $this->calls++;
        if ($this->during) {
            ($this->during)();
        }

        return $this->bytes;
    }
}

function fexFixture(bool $sourcePolicy = true, bool $providerPolicy = true): array
{
    $user = User::factory()->create(['name' => 'Shira Levi', 'active' => true]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage', 'leads.view.all', ...(new HistoryCapability)->permissions()]);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-external-origin', 'source_account' => 'fictional-account',
        'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $raw = '{"url":"https://documents.example.test/document/FICTIONAL?token=FICTIONAL_SECRET","text":"Fictional document","changed_at":null}';
    $history = app(Import::class)->create($user, $boundary, $batch['id'], ['board_id' => 'finance-board-fictional', 'source_id' => 'finance-item-fictional', 'kind' => 'reference',
        'owner_id' => null, 'placement' => 'internal', 'associations' => [], 'request_key' => (string) Str::uuid(), 'entry_request_key' => (string) Str::uuid()],
        ['label' => 'Fictional external document reference', 'facts' => [['key' => 'link-fictional', 'label' => 'Original document reference', 'value_kind' => 'link',
            'availability' => 'present', 'raw_json' => $raw, 'unit' => null, 'currency' => null]], 'body_html' => null,
            'author' => ['source_id' => null, 'name' => null], 'source_created_at' => null, 'source_updated_at' => null]);
    $source = ['role' => 'fixture-finance-external', 'kind' => 'external-document', 'board_id' => 'finance-board-fictional', 'item_id' => 'finance-item-fictional',
        'item_mapping_id' => $history['record_receipt']['mapping_id'], 'original_mapping_id' => $history['entry_receipt']['mapping_id'], 'original_revision' => 1,
        'column_id' => 'link-fictional', 'source_index' => 0, 'remote_provider' => 'fixture-remote', 'provider_document_id' => null, 'link_digest' => null];
    $policy = new class implements ExternalSourcePolicy
    {
        public bool $enabled = true;

        public ?Closure $during = null;

        public function authorize($actor, Batch $batch, Mapping $recordMapping, Mapping $entryMapping, Source $source): void
        {
            abort_unless($this->enabled && $batch->provider === 'fixture-external-origin' && $source->data['board_id'] === 'finance-board-fictional'
                && $source->data['item_id'] === 'finance-item-fictional' && $source->data['column_id'] === 'link-fictional'
                && $source->data['remote_provider'] === 'fixture-remote' && $source->data['provider_document_id'] === null, 403);
            if ($this->during) {
                ($this->during)();
            }
        }
    };
    if ($sourcePolicy) {
        app(Sources::class)->registerExternal('fixture-external-origin', 'fixture-finance-external', $policy);
    }
    $transport = new FinanceExternalFictionalTransport;
    $providers = new ExternalDocumentProviders($transport);
    if ($providerPolicy) {
        $providers->register('fixture-external-origin', 'fixture-finance-external', 'fixture-remote', new class implements ExternalDocumentProvider
        {
            public function hosts(): array
            {
                return ['documents.example.test'];
            }

            public function authorizeRoute(#[SensitiveParameter] string $url): void
            {
                abort_unless($url === 'https://documents.example.test/document/FICTIONAL?token=FICTIONAL_SECRET', 403);
            }
        });
    }
    app()->instance(ExternalDocumentProviders::class, $providers);

    return compact('user', 'ledger', 'boundary', 'batch', 'history', 'source', 'policy', 'transport') + ['key' => (string) Str::uuid()];
}

function fexImport(array $f, array $source = [], ?string $key = null): array
{
    return app(Importer::class)->importExternal($f['user'], $f['boundary'], $f['batch']['id'], $key ?? $f['key'], [...$f['source'], ...$source]);
}

it('retains actual external PDF bytes with genuine source occurrence and network-free replay', function () {
    $f = fexFixture();
    $saved = fexImport($f);
    $row = Attachment::sole();
    expect($saved['receipt']['state'])->toBe('verified')->and($f['transport']->calls)->toBe(1)
        ->and(file_get_contents(Storage::disk('local')->path($row->private_path)))->toBe($f['transport']->bytes)
        ->and($row->source_metadata['kind'])->toBe('external-document')->and($row->source_metadata['link_digest'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($row->source_metadata)->not->toHaveKey('asset_id')->and($row->source_metadata)->not->toHaveKey('url');
    $mapping = Mapping::findOrFail(Operation::findOrFail($row->operation_id)->mapping_id);
    expect($mapping->entity_type)->toBe('external-document-occurrence')->and($mapping->entity_id)->toBe('finance-item-fictional')
        ->and($mapping->target_role)->toBe('external-document');
    app()->instance(ExternalDocumentProviders::class, new ExternalDocumentProviders(new FinanceExternalFictionalTransport));
    expect(fexImport($f)['attachment_id'])->toBe($row->id)->and(fexImport($f, [], (string) Str::uuid())['attachment_id'])->toBe($row->id)
        ->and(Attachment::count())->toBe(1)->and($f['transport']->calls)->toBe(1);
    app()->instance(Sources::class, new Sources);
    $dto = app(Files::class)->forRecord($f['user'], $row->record_id);
    expect($dto[0]['source'])->toBe(['kind' => 'external-document', 'remote_provider' => 'fixture-remote', 'author' => ['name' => null],
        'created_at' => null, 'created_precision' => null, 'updated_at' => null, 'updated_precision' => null]);
    expect(json_encode($dto, JSON_THROW_ON_ERROR))->not->toContain('FICTIONAL_SECRET')->not->toContain('documents.example.test')->not->toContain('link_digest')->not->toContain('provider_document_id');
    $response = app(Files::class)->download($f['user'], $row->record_id, $row->id);
    ob_start();
    $response->sendContent();
    expect(ob_get_clean())->toBe($f['transport']->bytes);
});

it('refuses missing module or provider policy before selecting the protected facts payload', function (bool $module, bool $provider) {
    $f = fexFixture($module, $provider);
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = strtolower($query->sql);
    });
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(0)->and(Attachment::count())->toBe(0);
    foreach ($sql as $query) {
        if (str_contains($query, 'finance_history_entries')) {
            expect($query)->not->toContain('select *')->not->toContain('payload');
        }
    }
})->with([[false, false], [true, false]]);

it('rechecks native actor scope after metadata policy before protected payload selection', function () {
    $f = fexFixture();
    $f['policy']->during = fn () => $f['user']->forceFill(['active' => false])->save();
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(0)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(2);
});

it('rejects fake provider document IDs and mismatched facts revisions without fetching', function () {
    $f = fexFixture();
    foreach ([['provider_document_id' => 'guessed-document'], ['original_revision' => 2], ['column_id' => 'not-authorized']] as $source) {
        expect(fn () => fexImport($f, $source))->toThrow(HttpException::class);
    }
    expect($f['transport']->calls)->toBe(0)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(2);
});

it('refuses another module canonical custodian before loading link originals or fetching bytes', function () {
    $f = fexFixture();
    $key = (string) Str::uuid();
    $claim = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], Source::from($f['source'])->external()->identity(),
        ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('d', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $claim['id'], $key,
        ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => '991', 'result_fingerprint' => str_repeat('e', 64)]);
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(0)->and(Attachment::count())->toBe(0)->and(Mapping::findOrFail($claim['mapping_id'])->state)->toBe('verified');
});

it('rolls back native reservations when actor access is revoked during an approved fake download', function () {
    $f = fexFixture();
    $f['transport']->during = fn () => $f['user']->forceFill(['active' => false])->save();
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(1)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(2);
});

it('does not fetch or adopt an unresolved prior canonical reservation', function () {
    $f = fexFixture();
    $claim = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], Source::from($f['source'])->external()->identity(),
        ['request_key' => (string) Str::uuid(), 'revision' => 1, 'source_fingerprint' => str_repeat('d', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(0)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(3)
        ->and(Mapping::findOrFail($claim['mapping_id'])->state)->toBe('claimed');
});

it('preserves a competing module claim made during the approved fake download', function () {
    $f = fexFixture();
    $f['transport']->during = function () use ($f) {
        $key = (string) Str::uuid();
        $claim = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], Source::from($f['source'])->external()->identity(),
            ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('d', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
        $f['ledger']->finish($f['user'], $f['boundary'], $claim['id'], $key,
            ['state' => 'verified', 'target_type' => 'core.document', 'target_id' => '991', 'result_fingerprint' => str_repeat('e', 64)]);
    };
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(1)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(3);
    $mapping = Mapping::where('entity_type', 'external-document-occurrence')->sole();
    expect($mapping->state)->toBe('verified')->and($mapping->target_type)->toBe('core.document');
});

it('refuses non PDF downloaded bytes before any native file reservation', function () {
    $f = fexFixture();
    $f['transport']->bytes = 'Fictional plain text is not an external PDF.';
    expect(fn () => fexImport($f))->toThrow(ValidationException::class);
    expect($f['transport']->calls)->toBe(1)->and(Attachment::count())->toBe(0)->and(Operation::count())->toBe(2);
});

it('refuses changed retained field payload and requires current access at actual stream emission', function () {
    $f = fexFixture();
    $saved = fexImport($f);
    $row = Attachment::findOrFail($saved['attachment_id']);
    $response = app(Files::class)->download($f['user'], $row->record_id, $row->id);
    $f['user']->forceFill(['active' => false])->save();
    $denied = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (StreamedResponseException $error) {
        $denied = $error->getInnerException();
    } finally {
        $emitted = ob_get_clean();
    }
    expect($denied)->toBeInstanceOf(HttpException::class)->and($emitted)->toBe('');
    $f['user']->forceFill(['active' => true])->save();
    $entry = Entry::findOrFail($row->entry_id);
    $payload = $entry->payload;
    $payload['facts'][0]['raw_json'] = '{"url":"https://documents.example.test/changed","text":null}';
    DB::table('finance_history_entries')->where('id', $entry->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    expect(fn () => fexImport($f))->toThrow(HttpException::class);
    expect($f['transport']->calls)->toBe(1)->and(Attachment::count())->toBe(1);
});
