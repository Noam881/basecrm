<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\DocumentImporter;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\DocumentSources;
use Awove\Core\Imports\DocumentTransfer;
use Awove\Core\Imports\ExternalDocumentProvider;
use Awove\Core\Imports\ExternalDocumentProviders;
use Awove\Core\Imports\ExternalDocumentSource;
use Awove\Core\Imports\ExternalDocumentSourcePolicy;
use Awove\Core\Imports\HttpsFileTransport;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Imports\ReferenceSourcePolicy;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Document;
use Awove\Core\Services\Documents;
use Awove\Core\Services\Identities;
use Awove\Finance\History\Files\Importer;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(config('database.connections.pgsql.database'))->toBe('base_test')->and(DB::transactionLevel())->toBe(0);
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

class NativeExternalTransport extends HttpsFileTransport
{
    public int $calls = 0;

    public ?Closure $afterTransfer = null;

    public string $body = "%PDF-1.4\n% Fictional external document.\n%%EOF";

    protected function resolve(string $host): array
    {
        return ['93.184.216.34'];
    }

    protected function transfer(#[SensitiveParameter] string $url, array $options): array
    {
        $this->calls++;
        $options[CURLOPT_HEADERFUNCTION](null, "HTTP/2 200\r\n");
        $options[CURLOPT_WRITEFUNCTION](null, $this->body);
        if ($this->afterTransfer) {
            ($this->afterTransfer)();
        }

        return ['ok' => true, 'status' => 200, 'address' => '93.184.216.34'];
    }
}

function coreExternalFixture(bool $sourcePolicy = true, bool $provider = true): array
{
    $user = User::factory()->create(['name' => 'Yael Cohen', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage', 'identities.view.all', 'leads.view.all', 'leads.edit.all']);
    $identity = app(Identities::class)->create($user, 'contacts', ['name' => 'Noa Levi']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fixture-links', 'source_account' => '8800', 'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $key = (string) Str::uuid();
    $parent = $ledger->claim($user, $boundary, $batch['id'], ['board_id' => '9001', 'entity_type' => 'item', 'entity_id' => '9002', 'target_role' => 'contact', 'relation_key' => 'primary'], ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', 'fictional source'), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $ledger->finish($user, $boundary, $parent['id'], $key, ['state' => 'verified', 'target_type' => 'core.contact', 'target_id' => (string) $identity->id, 'result_fingerprint' => hash('sha256', 'fictional target')]);
    app(DocumentSources::class)->register('fixture-links', 'link-originals', new class implements ReferenceSourcePolicy
    {
        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source): void
        {
            abort_unless($source->data['role'] === 'link-originals', 403);
        }

        public function authorizeFields($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source, array $columns): void
        {
            abort_unless($columns === ['proposal_link'], 403);
        }
    });
    $original = ['role' => 'link-originals', 'entity_type' => 'item', 'source_id' => '9002', 'source_parent_id' => '9002', 'source_item_mapping_id' => $parent['mapping_id'], 'kind' => 'generated-reference', 'column_id' => null, 'source_index' => null, 'update_id' => null, 'reply_id' => null, 'history_mapping_id' => null, 'author' => ['source_id' => '-4', 'name' => null], 'source_created_at' => null, 'source_updated_at' => null, 'parent_item_id' => null, 'reference_revision' => 1, 'review_flags' => [], 'reference_columns' => ['proposal_link']];
    $raw = '{"url":"https://docs.example.test/download?token=fictional-private-token","text":"Fictional proposal"}';
    $reference = app(DocumentImporter::class)->importReference($user, $boundary, $batch['id'], $parent['mapping_id'], (string) Str::uuid(), $original, ['cells' => [['id' => 'proposal_link', 'label' => 'Proposal', 'type' => 'link', 'representation' => 'json-string', 'available' => true, 'value' => $raw]]]);
    $source = ['role' => 'external-links', 'kind' => 'external-document', 'board_id' => '9001', 'item_id' => '9002', 'item_mapping_id' => $parent['mapping_id'], 'original_mapping_id' => Operation::findOrFail($reference['receipt']['id'])->mapping_id, 'original_revision' => 1, 'column_id' => 'proposal_link', 'source_index' => 0, 'remote_provider' => 'fixture-documents', 'provider_document_id' => null, 'link_digest' => null];
    if ($sourcePolicy) {
        app(DocumentSources::class)->register('fixture-links', 'external-links', new class implements ExternalDocumentSourcePolicy
        {
            public function authorize($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source): void
            {
                abort_unless($source->data['column_id'] === 'proposal_link' && $source->data['provider_document_id'] === null, 403);
            }
        });
    }
    $transport = new NativeExternalTransport;
    $providers = new ExternalDocumentProviders($transport);
    app()->instance(ExternalDocumentProviders::class, $providers);
    if ($provider) {
        $providers->register('fixture-links', 'external-links', 'fixture-documents', new class implements ExternalDocumentProvider
        {
            public function hosts(): array
            {
                return ['docs.example.test'];
            }

            public function authorizeRoute(#[SensitiveParameter] string $url): void
            {
                abort_unless(parse_url($url, PHP_URL_PATH) === '/download', 403);
            }
        });
    }

    return compact('user', 'identity', 'ledger', 'boundary', 'batch', 'parent', 'reference', 'source', 'transport', 'raw') + ['key' => (string) Str::uuid()];
}

function importCoreExternal(array $f, ?string $key = null, ?array $source = null): array
{
    return app(DocumentImporter::class)->importExternal($f['user'], $f['boundary'], $f['batch']['id'], $f['parent']['mapping_id'], $key ?? $f['key'], $source ?? $f['source']);
}

it('imports actual private bytes with a truthful occurrence and replays without a provider request', function () {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $doc = Document::findOrFail($result['document_id']);
    $transfer = $doc->importTransfer()->firstOrFail();
    $map = Mapping::findOrFail(Operation::findOrFail($transfer->operation_id)->mapping_id);
    expect($result['receipt']['state'])->toBe('verified')->and($f['transport']->calls)->toBe(1)->and($map->entity_type)->toBe('external-document-occurrence')->and($map->entity_id)->toBe('9002')->and($map->target_role)->toBe('external-document')
        ->and($transfer->sourceContext()->data)->not->toHaveKey('asset_id')->and($doc->sha256)->toBe(hash('sha256', $f['transport']->body));
    expect(Storage::disk('local')->get($doc->private_path))->toBe($f['transport']->body);
    app()->instance(ExternalDocumentProviders::class, new ExternalDocumentProviders(new NativeExternalTransport));
    expect(importCoreExternal($f)['document_id'])->toBe($doc->id)->and(importCoreExternal($f, (string) Str::uuid())['document_id'])->toBe($doc->id)->and($f['transport']->calls)->toBe(1)->and(Document::count())->toBe(2)->and(DocumentTransfer::count())->toBe(2);
    $response = $this->actingAs($f['user'])->getJson('/people/contacts/'.$f['identity']->id.'/documents')->assertOk();
    expect($response->getContent())->not->toContain('fictional-private-token', 'provider_document_id', 'link_digest', 'source_metadata');
    $this->get('/people/contacts/'.$f['identity']->id.'/documents/'.$doc->id.'/download')->assertOk()->assertDownload();
});

it('requires both explicit source and provider policy before fetching or reading original bytes', function (bool $source, bool $provider) {
    $f = coreExternalFixture($source, $provider);
    $original = Document::findOrFail($f['reference']['document_id']);
    Storage::disk('local')->put($original->private_path, 'corrupted private original');
    expect(fn () => importCoreExternal($f))->toThrow(HttpException::class, $source ? 'provider is not registered' : 'not authorized');
    expect($f['transport']->calls)->toBe(0)->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
})->with([[false, true], [true, false]]);

it('refuses another module custody before raw resolution and does not poison its mapping', function () {
    $f = coreExternalFixture();
    $source = ExternalDocumentSource::from($f['source']);
    $key = (string) Str::uuid();
    $claim = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], $source->identity(), ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => str_repeat('d', 64), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $claim['id'], $key, ['state' => 'verified', 'target_type' => 'finance.history-attachment', 'target_id' => (string) Str::uuid(), 'result_fingerprint' => str_repeat('e', 64)]);
    expect(fn () => importCoreExternal($f))->toThrow(HttpException::class, 'another custodian');
    expect(Mapping::findOrFail($claim['mapping_id'])->state)->toBe('verified')->and($f['transport']->calls)->toBe(0);
});

it('refuses HTML returned by a provider and late permission revocation without reserving output bytes', function (bool $revoke) {
    $f = coreExternalFixture();
    if ($revoke) {
        $f['transport']->afterTransfer = fn () => $f['user']->revokePermissionTo('imports.manage');
    } else {
        $f['transport']->body = '<html>Fictional sign-in page</html>';
    }
    expect(fn () => importCoreExternal($f))->toThrow(Exception::class);
    expect($f['transport']->calls)->toBe(1)->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
})->with([false, true]);

it('preserves a committed lost acknowledgement and permits only exact journal replay', function () {
    $f = coreExternalFixture();
    $lost = false;
    Event::listen(TransactionCommitted::class, function () use (&$lost) {
        if (! $lost && DB::transactionLevel() === 0 && DocumentTransfer::where('source_metadata->kind', 'external-document')->where('state', 'committed')->exists()) {
            $lost = true;
            throw new RuntimeException('Fictional lost acknowledgement');
        }
    });
    expect(fn () => importCoreExternal($f))->toThrow(RuntimeException::class);
    expect($lost)->toBeTrue()->and(Document::count())->toBe(2)->and(DocumentTransfer::where('source_metadata->kind', 'external-document')->sole()->state)->toBe('committed');
    $result = importCoreExternal($f);
    expect($result['receipt']['state'])->toBe('verified')->and($f['transport']->calls)->toBe(1)->and(Document::count())->toBe(2);
});

it('emits zero bytes when authority changes after constructing a native download', function () {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $doc = Document::findOrFail($result['document_id']);
    $response = app(Documents::class)->download($f['user'], 'contacts', $f['identity']->id, $doc);
    DB::table('users')->where('id', $f['user']->id)->update(['active' => false]);
    $error = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (Throwable $caught) {
        $error = $caught;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($error)->not->toBeNull()->and($bytes)->toBe('');
});

it('rechecks the current Source parent after the metadata identity Gate callback', function () {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $doc = Document::findOrFail($result['document_id']);
    $views = 0;
    $mutateAt = PHP_INT_MAX;
    Gate::after(function ($user, $ability, $allowed, $arguments) use ($f, &$views, &$mutateAt) {
        if ($ability === 'view' && ($arguments[0] ?? null) instanceof Contact && $arguments[0]->id === $f['identity']->id) {
            $views++;
            if ($views === $mutateAt) {
                DB::table('crm_import_mappings')->where('id', $f['parent']['mapping_id'])->update(['entity_id' => 'changed-source-parent']);
            }
        }
    });
    app(DocumentImporter::class)->authorizeRead($f['user'], $doc);
    $mutateAt = $views + 1;
    $views = 0;
    expect(fn () => app(DocumentImporter::class)->sourceMetadata($f['user'], $doc))->toThrow(HttpException::class, 'Source parent changed');
});

it('emits zero bytes when an already opened descriptor changes before delayed streaming', function () {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $doc = Document::findOrFail($result['document_id']);
    $response = app(Documents::class)->download($f['user'], 'contacts', $f['identity']->id, $doc);
    Storage::disk('local')->put($doc->private_path, str_repeat('X', $doc->size_bytes));
    $error = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (Throwable $caught) {
        $error = $caught;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($error)->not->toBeNull()->and($bytes)->toBe('');
});

it('keeps an expired reservation inspectable without activating or deleting output bytes', function () {
    $f = coreExternalFixture();
    $expired = false;
    Event::listen(TransactionCommitted::class, function () use (&$expired) {
        if (! $expired && DB::transactionLevel() === 0 && ($row = DocumentTransfer::where('source_metadata->kind', 'external-document')->where('state', 'reserved')->first())) {
            $expired = true;
            DB::table('crm_import_operations')->where('id', $row->operation_id)->update(['reservation_expires_at' => now()->subSecond()]);
        }
    });
    expect(fn () => importCoreExternal($f))->toThrow(HttpException::class, 'requires reconciliation');
    $row = DocumentTransfer::where('source_metadata->kind', 'external-document')->sole();
    expect($expired)->toBeTrue()->and($row->state)->toBe('reserved')->and(Document::count())->toBe(1)
        ->and(Storage::disk('local')->exists($row->private_path))->toBeFalse()->and($f['transport']->calls)->toBe(1);
    $inspection = app(DocumentImporter::class)->reconcile($f['user'], $f['boundary'], $row->id);
    expect($inspection['exists'])->toBeFalse();
});

it('refuses an ambient transaction before resolving or fetching an external original', function () {
    $f = coreExternalFixture();
    DB::beginTransaction();
    try {
        expect(fn () => importCoreExternal($f))->toThrow(HttpException::class, 'committed transaction boundary');
    } finally {
        DB::rollBack();
    }
    expect($f['transport']->calls)->toBe(0)->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
});

it('binds retained reads to their exact canonical occurrence and original context fingerprint', function (string $change) {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $document = Document::findOrFail($result['document_id']);
    $operation = Operation::findOrFail($document->importTransfer()->firstOrFail()->operation_id);
    $mappingId = $change === 'canonical' ? $operation->mapping_id : $f['parent']['mapping_id'];
    DB::table('crm_import_mappings')->where('id', $mappingId)->update(['relation_key' => 'changed-reviewed-source-context']);
    expect(fn () => app(DocumentImporter::class)->authorizeRead($f['user'], $document))->toThrow(HttpException::class, 'retained context changed');
    expect($f['transport']->calls)->toBe(1)->and(Document::count())->toBe(2);
})->with(['canonical', 'parent-proof']);

it('rejects wrong-variant external input before legacy parsing without disclosing forbidden URLs', function (bool $finance) {
    $f = coreExternalFixture();
    $input = [...$f['source'], 'kind' => 'file-column', 'url' => 'https://docs.example.test/forbidden?token=FICTIONAL_WRONG_VARIANT_SECRET'];
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    try {
        try {
            if ($finance) {
                app(Importer::class)->importExternal($f['user'], $f['boundary'], $f['batch']['id'], $f['key'], $input);
            } else {
                app(DocumentImporter::class)->importExternal($f['user'], $f['boundary'], $f['batch']['id'], $f['parent']['mapping_id'], $f['key'], $input);
            }
            test()->fail('Wrong external variant was accepted.');
        } catch (HttpException $error) {
            expect($error->getStatusCode())->toBe(422)->and($error->__toString())->not->toContain('FICTIONAL_WRONG_VARIANT_SECRET');
        }
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
    expect($f['transport']->calls)->toBe(0)->and(Document::count())->toBe(1);
})->with([false, true]);

it('rechecks an inaccessible associated Company on a readonly owned Contact before delayed bytes', function () {
    $f = coreExternalFixture();
    $result = importCoreExternal($f);
    $document = Document::findOrFail($result['document_id']);
    $response = app(Documents::class)->download($f['user'], 'contacts', $f['identity']->id, $document);
    $other = User::factory()->create(['name' => 'Tamar Shalev', 'active' => true]);
    $company = app(Identities::class)->create($f['user'], 'companies', ['name' => 'Rimon Office']);
    DB::table('crm_companies')->where('id', $company->id)->update(['created_by' => $other->id]);
    DB::table('crm_contacts')->where('id', $f['identity']->id)->update(['company_id' => $company->id]);
    $f['user']->revokePermissionTo(['identities.manage', 'identities.view.all']);
    expect(Gate::forUser($f['user']->fresh())->allows('view', $f['identity']->fresh()))->toBeTrue()
        ->and(Gate::forUser($f['user']->fresh())->allows('view', $company->fresh()))->toBeFalse();
    $error = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (Throwable $caught) {
        $error = $caught;
    } finally {
        $bytes = ob_get_clean();
    }
    expect($error)->not->toBeNull()->and($bytes)->toBe('')->and($f['transport']->calls)->toBe(1);
});
