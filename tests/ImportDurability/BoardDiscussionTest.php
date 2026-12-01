<?php

use App\Models\User;
use Awove\Core\Imports\Batch;
use Awove\Core\Imports\BoardDiscussionOriginals;
use Awove\Core\Imports\BoardDiscussionSourcePolicy;
use Awove\Core\Imports\DocumentImporter;
use Awove\Core\Imports\DocumentSource;
use Awove\Core\Imports\DocumentSources;
use Awove\Core\Imports\DocumentTransfer;
use Awove\Core\Imports\Ledger;
use Awove\Core\Imports\Mapping;
use Awove\Core\Imports\Operation;
use Awove\Core\Models\Activity;
use Awove\Core\Models\Document;
use Awove\Core\Models\Lead;
use Awove\Core\Services\Documents;
use Awove\Core\Services\Identities;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Exceptions\StreamedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
    $GLOBALS['board_discussion_fixture_files'] = [];
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($GLOBALS['board_discussion_fixture_files'] ?? [] as $path) {
        if (is_file($path) && ! is_link($path)) {
            unlink($path);
        }
    }
    expect(DB::selectOne('SELECT current_database() AS name')->name)->toBe('base_test');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    RefreshDatabaseState::$migrated = false;
});

function boardDiscussionMapping(array $f, string $board, string $kind, string $id, string $role, int $companyId, string $relation = 'primary'): int
{
    $key = (string) Str::uuid();
    $r = $f['ledger']->claim($f['user'], $f['boundary'], $f['batch']['id'], [
        'board_id' => $board, 'entity_type' => $kind, 'entity_id' => $id, 'target_role' => $role, 'relation_key' => $relation,
    ], ['request_key' => $key, 'revision' => 1, 'source_fingerprint' => hash('sha256', $board.':'.$id), 'target_fingerprint' => null, 'previous_receipt_id' => null]);
    $f['ledger']->finish($f['user'], $f['boundary'], $r['id'], $key, [
        'state' => 'verified', 'target_type' => 'core.company', 'target_id' => (string) $companyId,
        'result_fingerprint' => hash('sha256', 'Fictional retained Company '.$companyId),
    ]);

    return $r['mapping_id'];
}

function boardDiscussionFixture(): array
{
    $user = User::factory()->create(['name' => 'Shira Levi', 'active' => true, 'email_verified_at' => now()]);
    $user->assignRole('Employee');
    $user->givePermissionTo(['imports.manage', 'identities.manage']);
    $company = app(Identities::class)->create($user, 'companies', ['name' => 'Cedar Studio']);
    $ledger = app(Ledger::class);
    $boundary = $ledger->boundary($user);
    $batch = $ledger->start($user, $boundary, ['batch_key' => (string) Str::uuid(), 'provider' => 'fictional-board',
        'source_account' => '8800', 'mapping_revision' => str_repeat('a', 64), 'code_revision' => str_repeat('b', 40), 'plan_revision' => str_repeat('c', 64)]);
    $f = compact('user', 'company', 'ledger', 'boundary', 'batch');
    $f['identity_map'] = boardDiscussionMapping($f, 'account', 'account', '8800', 'internal-company', $company->id);
    $f['board_map'] = boardDiscussionMapping($f, '2200', 'board', '2200', 'internal-board-context', $company->id);
    app(DocumentSources::class)->register('fictional-board', 'board-review', new class($f['identity_map'], $f['board_map'], $company->id) implements BoardDiscussionSourcePolicy
    {
        public function __construct(private int $identityId, private int $boardId, private int $companyId) {}

        public function authorize($actor, Batch $batch, Mapping $identity, Mapping $sourceItem, DocumentSource $source): void
        {
            abort_unless($batch->source_account === '8800' && $sourceItem->entity_type === 'board' && $sourceItem->entity_id === '2200'
                && $identity->target_role === 'internal-company' && $source->data['role'] === 'board-review'
                && $identity->id === $this->identityId && $sourceItem->id === $this->boardId
                && $identity->target_id === (string) $this->companyId && $sourceItem->target_id === (string) $this->companyId, 403);
        }

        public function authorizeDiscussion($actor, Batch $batch, Mapping $identity, Mapping $sourceBoard, DocumentSource $source, array $payload): void
        {
            $this->authorize($actor, $batch, $identity, $sourceBoard, $source);
            abort_unless($payload['board_id'] === '2200' && $payload['post']['id'] === '1007', 403);
        }
    });
    $post = ['id' => '1007', 'item_id' => null, 'body' => "  <p>Fictional original <script>text</script></p>\n", 'creator_id' => '-4', 'creator_name' => 'Yael Cohen',
        'created_at' => '2024-02-29', 'updated_at' => null, 'assets' => [['id' => '3001']],
        'replies' => [['id' => '1008', 'parent_id' => '1007', 'body' => " Exact reply\n", 'creator_id' => '000077', 'creator_name' => 'Noa Levi',
            'created_at' => '2024-03-01T14:00:00.123456789+02:00', 'updated_at' => null, 'assets' => [['id' => '3002']]]]];
    $f['payload'] = ['board_id' => '2200', 'post' => $post];
    $f['source'] = ['role' => 'board-review', 'entity_type' => 'board-post', 'source_id' => '1007', 'source_parent_id' => '2200',
        'source_board_mapping_id' => $f['board_map'], 'kind' => 'generated-board-discussion', 'post_id' => '1007', 'reply_id' => null,
        'thread_mapping_id' => null, 'access_scope' => 'import-review', 'review_flags' => ['source_board_discussion_purpose_unresolved'],
        'discussion_revision' => 1, ...BoardDiscussionOriginals::attribution($post)];
    $f['key'] = (string) Str::uuid();

    return $f;
}

function importBoardDiscussion(array $f): array
{
    return app(DocumentImporter::class)->importBoardDiscussion($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $f['key'], $f['source'], $f['payload']);
}

function boardDiscussionAttachment(array $f, array $root, bool $reply = false, string $asset = '3001'): array
{
    // No independent asset-uploader/time proof exists in this fixture; never borrow the post's author.
    return [...$f['source'], 'entity_type' => 'asset', 'source_id' => $asset, 'kind' => 'board-discussion-attachment',
        'reply_id' => $reply ? '1008' : null, 'thread_mapping_id' => $root['receipt']['mapping_id'],
        'author' => ['source_id' => null, 'name' => null], 'source_created_at' => null, 'source_updated_at' => null];
}

function boardDiscussionImage(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'fictional-board-image-');
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1kAAAAASUVORK5CYII=', true));
    $GLOBALS['board_discussion_fixture_files'][] = $path;

    return new UploadedFile($path, 'Fictional discussion image.png', null, null, true);
}

it('durably retains exact board originals without inventing an Item Activity Lead or source timestamp', function () {
    $f = boardDiscussionFixture();
    $r = importBoardDiscussion($f);
    $doc = Document::findOrFail($r['document_id']);
    $bytes = Storage::disk('local')->get($doc->private_path);
    $export = json_decode(substr($bytes, strlen(BoardDiscussionOriginals::HEADER)), true, 64, JSON_THROW_ON_ERROR);
    expect($export['originals'])->toBe($f['payload'])->and($export['board_id'])->toBe('2200')
        ->and($export['source']['entity_type'])->toBe('board-post')->and($export['source']['source_id'])->toBe('1007')
        ->and($bytes)->not->toContain('<script>')->and($doc->mime_type)->toBe('text/plain')
        ->and(Storage::disk('local')->getVisibility($doc->private_path))->toBe('private')
        ->and(Lead::count())->toBe(0)->and(Activity::count())->toBe(0)
        ->and(Mapping::where('entity_type', 'item')->count())->toBe(0)
        ->and($r['receipt']['state'])->toBe('verified')->and(DocumentTransfer::sole()->state)->toBe('committed');
    $meta = app(DocumentImporter::class)->sourceMetadata($f['user'], $doc);
    expect($meta['kind'])->toBe('generated-board-discussion')->and($meta['access_scope'])->toBe('import-review')
        ->and($meta['board_id'])->toBe('2200')->and($meta['post_id'])->toBe('1007')
        ->and($meta['source_created_at'])->toBeNull()->and($meta['author']['name'])->toBe('Yael Cohen');
    expect(importBoardDiscussion($f)['document_id'])->toBe($doc->id);
    $f['key'] = (string) Str::uuid();
    expect(importBoardDiscussion($f)['document_id'])->toBe($doc->id)->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
});

it('retains genuine root and reply images only through their verified retained thread and native MIME policy', function () {
    $f = boardDiscussionFixture();
    $root = importBoardDiscussion($f);
    foreach ([false, true] as $reply) {
        $source = boardDiscussionAttachment($f, $root, $reply, $reply ? '3002' : '3001');
        app(DocumentImporter::class)->authorizeSource($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $source);
        $file = boardDiscussionImage();
        $key = (string) Str::uuid();
        $r = app(DocumentImporter::class)->import($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $key, $source, $file);
        $doc = Document::findOrFail($r['document_id']);
        expect(Storage::disk('local')->get($doc->private_path))->toBe(file_get_contents($file->getRealPath()))
            ->and($doc->mime_type)->toBe('image/png')->and($r['receipt']['state'])->toBe('verified');
        $meta = app(DocumentImporter::class)->sourceMetadata($f['user'], $doc);
        expect($meta['author']['name'])->toBeNull()->and($meta['source_created_at'])->toBeNull();
        app(Documents::class)->verifyStored($doc);
        expect(app(DocumentImporter::class)->import($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $key, $source, $file)['document_id'])->toBe($doc->id);
    }
    expect(Document::count())->toBe(3)->and(DocumentTransfer::count())->toBe(3)->and(Activity::count())->toBe(0);
});

it('rejects nonimage board attachments even when their asset membership is genuine', function (string $kind) {
    $f = boardDiscussionFixture();
    $root = importBoardDiscussion($f);
    $path = tempnam(sys_get_temp_dir(), 'fictional-board-rejected-');
    file_put_contents($path, $kind === 'pdf' ? "%PDF-1.4\n% Fictional source PDF.\n%%EOF" : 'Fictional ordinary text masquerading as an image.');
    $GLOBALS['board_discussion_fixture_files'][] = $path;
    $file = new UploadedFile($path, $kind === 'pdf' ? 'Fictional discussion.pdf' : 'Fictional discussion.png', null, null, true);
    expect(fn () => app(DocumentImporter::class)->import($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'],
        (string) Str::uuid(), boardDiscussionAttachment($f, $root), $file))
        ->toThrow($kind === 'pdf' ? HttpException::class : ValidationException::class);
    expect(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
})->with(['pdf', 'fake-png']);

it('refuses source substitutions before creating any thread document', function (string $change) {
    $f = boardDiscussionFixture();
    match ($change) {
        'item' => $f['source']['source_board_mapping_id'] = boardDiscussionMapping($f, '2200', 'item', '2200', 'internal-board-context', $f['company']->id),
        'board' => $f['source']['source_parent_id'] = '2201',
        'account' => $f['identity_map'] = boardDiscussionMapping($f, 'account', 'account', '8801', 'internal-company', $f['company']->id),
        'company' => $f['identity_map'] = boardDiscussionMapping($f, 'account', 'account', '8800', 'other-company', app(Identities::class)->create($f['user'], 'companies', ['name' => 'Olive Studio'])->id),
        'reply' => $f['payload']['post']['replies'][0]['parent_id'] = '1009',
    };
    expect(fn () => importBoardDiscussion($f))->toThrow(HttpException::class);
    expect(Document::count())->toBe(0)->and(DocumentTransfer::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['item', 'board', 'account', 'company', 'reply']);

it('requires the owning policy approved Company and context descriptors even for an otherwise verified alternate pair', function () {
    $f = boardDiscussionFixture();
    $company = app(Identities::class)->create($f['user'], 'companies', ['name' => 'Olive Studio']);
    $f['identity_map'] = boardDiscussionMapping($f, 'account', 'account', '8800', 'internal-company', $company->id, 'alternate');
    $f['source']['source_board_mapping_id'] = boardDiscussionMapping($f, '2200', 'board', '2200', 'internal-board-context', $company->id, 'alternate');
    expect(Mapping::findOrFail($f['identity_map'])->state)->toBe('verified')
        ->and(Mapping::findOrFail($f['source']['source_board_mapping_id'])->state)->toBe('verified');
    try {
        importBoardDiscussion($f);
        test()->fail('An alternate Company cannot replace the registered ordinary ownership policy.');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(403);
    }
    expect(Document::count())->toBe(0)->and(DocumentTransfer::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('never reinterprets old source kinds as board discussions or accepts unregistered ownership', function () {
    $f = boardDiscussionFixture();
    $f['source']['kind'] = 'file-column';
    expect(fn () => importBoardDiscussion($f))->toThrow(ValidationException::class);
    $f['source']['kind'] = 'generated-board-discussion';
    $f['source']['role'] = 'unregistered-board-review';
    expect(fn () => importBoardDiscussion($f))->toThrow(HttpException::class);
    expect(Document::count())->toBe(0)->and(DocumentTransfer::count())->toBe(0);
});

it('requires exact retained root reply and asset membership before attachment intake', function (string $change) {
    $f = boardDiscussionFixture();
    $root = importBoardDiscussion($f);
    $source = boardDiscussionAttachment($f, $root);
    match ($change) {
        'post' => $source['post_id'] = '1009',
        'reply' => $source['reply_id'] = '1008',
        'asset' => $source['source_id'] = '3009',
        'unretained' => $source['thread_mapping_id'] = $f['board_map'],
    };
    expect(fn () => app(DocumentImporter::class)->authorizeSource($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], $source))->toThrow(HttpException::class);
    expect(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1);
})->with(['post', 'reply', 'asset', 'unretained']);

it('rejects changed same-revision originals and retained byte corruption without duplicate target files', function () {
    $f = boardDiscussionFixture();
    $r = importBoardDiscussion($f);
    $original = $f['payload'];
    $f['payload']['post']['body'] = 'Changed fictional original';
    expect(fn () => importBoardDiscussion($f))->toThrow(HttpException::class);
    $f['payload'] = $original;
    expect(Mapping::findOrFail($r['receipt']['mapping_id'])->state)->toBe('verified');
    $doc = Document::findOrFail($r['document_id']);
    Storage::disk('local')->put($doc->private_path, 'Corrupted fictional retained bytes');
    expect(fn () => app(DocumentImporter::class)->authorizeSource($f['user'], $f['boundary'], $f['batch']['id'], $f['identity_map'], boardDiscussionAttachment($f, $r)))->toThrow(HttpException::class);
    expect(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1)->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('quarantines a new request for changed board originals instead of accepting another document', function () {
    $f = boardDiscussionFixture();
    $root = importBoardDiscussion($f);
    $f['payload']['post']['body'] = 'Changed fictional original';
    $f['key'] = (string) Str::uuid();
    $conflict = importBoardDiscussion($f);
    expect($conflict['receipt']['state'])->toBe('conflict')->and($conflict['document_id'])->toBeNull()
        ->and(Mapping::findOrFail($root['receipt']['mapping_id'])->state)->toBe('conflict')
        ->and(Document::count())->toBe(1)->and(DocumentTransfer::count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('hides board review originals and images from ordinary profile readers and revoked import administrators', function () {
    $f = boardDiscussionFixture();
    $r = importBoardDiscussion($f);
    $reader = User::factory()->create(['name' => 'Noa Levi', 'active' => true, 'email_verified_at' => now()]);
    $reader->assignRole('Employee');
    $reader->givePermissionTo('identities.manage');
    $url = '/people/companies/'.$f['company']->id.'/documents';
    $this->actingAs($reader)->getJson($url)->assertOk()->assertJsonCount(0, 'documents');
    $this->get($url.'/'.$r['document_id'].'/download')->assertForbidden();
    expect(fn () => app(DocumentImporter::class)->sourceMetadata($reader, Document::findOrFail($r['document_id'])))->toThrow(HttpException::class);
    $this->actingAs($f['user'])->getJson($url)->assertOk()->assertJsonPath('documents.0.source.kind', 'generated-board-discussion');
    $f['user']->revokePermissionTo('imports.manage');
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'documents');
    $this->get($url.'/'.$r['document_id'].'/download')->assertForbidden();
});

it('emits zero board discussion bytes after late permission account or board revocation', function (string $change) {
    $f = boardDiscussionFixture();
    $r = importBoardDiscussion($f);
    $doc = Document::findOrFail($r['document_id']);
    $response = app(Documents::class)->download($f['user'], 'companies', $f['company']->id, $doc);
    $path = Storage::disk('local')->path($doc->private_path);
    $handles = array_values(array_filter(get_resources('stream'), fn ($stream) => (stream_get_meta_data($stream)['uri'] ?? null) === $path));
    expect($handles)->toHaveCount(1);
    match ($change) {
        'permission' => $f['user']->revokePermissionTo('imports.manage'),
        'account' => DB::table('crm_import_mappings')->where('id', $f['identity_map'])->update(['entity_id' => '8801']),
        'board' => DB::table('crm_import_mappings')->where('id', $f['board_map'])->update(['entity_type' => 'item']),
    };
    $error = null;
    ob_start();
    try {
        $response->sendContent();
    } catch (StreamedResponseException $failure) {
        $error = $failure->getInnerException();
    } finally {
        $output = ob_get_contents();
        ob_end_clean();
    }
    expect($error)->toBeInstanceOf(HttpException::class)->and($output)->toBe('')->and(is_resource($handles[0]))->toBeFalse();
})->with(['permission', 'account', 'board']);

it('rolls back board completion when import authority disappears at the final receipt event', function () {
    $f = boardDiscussionFixture();
    Event::listen('eloquent.updated: '.Operation::class, function ($operation) use ($f) {
        if ($operation->state === 'verified' && $operation->result_target_type === 'core.document') {
            $f['user']->revokePermissionTo('imports.manage');
        }
    });
    try {
        expect(fn () => importBoardDiscussion($f))->toThrow(HttpException::class);
    } finally {
        Event::forget('eloquent.updated: '.Operation::class);
    }
    expect(Document::count())->toBe(0)->and(DocumentTransfer::sole()->state)->toBe('reserved')
        ->and(Operation::findOrFail(DocumentTransfer::sole()->operation_id)->state)->toBe('claimed');
});
