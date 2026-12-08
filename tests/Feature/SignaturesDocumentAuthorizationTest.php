<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Contact;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Templates;
use Awove\Signatures\Services\Workflow;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-08T10:00:00+02:00'));
    $manifest = Installation::manifest();
    $manifest['modules'] = ['signatures'];
    $manifest['timezone'] = 'Asia/Jerusalem';
    $path = tempnam(sys_get_temp_dir(), 'signature-document-authorization-');
    file_put_contents($path, json_encode($manifest));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
    Queue::fake();
    Mail::fake();
    $pdf = Mockery::mock(Pdf::class);
    $pdf->shouldReceive('ready')->andReturn(true);
    $pdf->shouldReceive('inspect')->andReturn(['page_count' => 2, 'pages' => [
        ['page' => 1, 'width' => 595.276, 'height' => 841.89, 'rotation' => 0],
        ['page' => 2, 'width' => 841.89, 'height' => 595.276, 'rotation' => 90],
    ]]);
    $pdf->shouldReceive('preview')->andReturn('synthetic-png');
    $pdf->shouldReceive('render')->andReturnUsing(fn ($bytes) => $bytes);
    app()->instance(Pdf::class, $pdf);
});

afterEach(function () {
    @unlink(config('core.manifest'));
    $this->travelBack();
});

function sdaEmployee(): User
{
    $user = User::factory()->create(['name' => 'Noa Cohen', 'email' => 'noa.authorization@example.test']);
    $user->assignRole('Employee');
    $user->givePermissionTo(['signatures.view.own', 'signatures.prepare', 'signatures.templates.manage']);
    expect($user->active)->toBeTrue()->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->hasRole('Administrator'))->toBeFalse()->and($user->can('signatures.documents.view'))->toBeFalse();

    return $user;
}

/** A valid sender field is deliberately retained; an unknown field would not reproduce the leak. */
function sdaDraft(User $user): SignatureRequest
{
    $template = app(Templates::class)->create($user, [
        'name' => 'Synthetic document authorization agreement', 'language' => 'en', 'verification_policy' => 'email',
        'consent_text' => 'Synthetic consent only', 'consent_version' => 'authorization-test-1', 'document_type' => 'demo', 'retention_years' => 1,
        'roles' => [['key' => 'signer', 'label' => 'Signer', 'order' => 1]],
        'fields' => [
            ['key' => 'confidential_fee', 'label' => 'Confidential fee', 'type' => 'text', 'source' => 'sender', 'role' => null, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .1, 'width' => .8, 'height' => .08, 'font_size' => 12],
            ['key' => 'client_name', 'label' => 'Client name', 'type' => 'text', 'source' => 'contact.name', 'role' => null, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .2, 'width' => .8, 'height' => .05, 'font_size' => 12],
            ['key' => 'signature', 'label' => 'Signature', 'type' => 'signature', 'source' => 'recipient', 'role' => 'signer', 'required' => true, 'page' => 1, 'x' => .1, 'y' => .3, 'width' => .6, 'height' => .1, 'font_size' => 12],
        ],
    ], UploadedFile::fake()->createWithContent('synthetic-agreement.pdf', file_get_contents(base_path('tests/Fixtures/signatures/demo.pdf'))));
    $contact = Contact::create(['name' => 'Yael Shalev', 'email' => 'yael.authorization@example.test', 'created_by' => $user->id, 'search_key' => 'yaelshalev']);

    return app(Workflow::class)->prepare($user, [
        'template_version_id' => $template->current_version_id, 'contact_id' => $contact->id,
        'values' => ['confidential_fee' => 'SYNTHETIC-CONFIDENTIAL-FEE-4821'],
        'recipients' => [['role' => 'signer', 'name' => 'Yael Shalev', 'email' => 'yael.signer@example.test', 'capacity' => 'Synthetic individual']],
        'explanation' => ['performed_at' => now()->subMinutes(5)->toIso8601String(), 'method' => 'phone', 'language' => 'English', 'summary' => 'SYNTHETIC-EXPLANATION-4821'],
    ]);
}

function sdaEdit(SignatureRequest $draft): array
{
    return ['draft_id' => $draft->id, 'version' => $draft->version, 'template_version_id' => $draft->template_version_id,
        'contact_id' => $draft->contact_id, 'title' => 'Synthetic corrected draft', 'values' => $draft->frozen_values,
        'explanation' => $draft->frozen_config['explanation'],
        'recipients' => $draft->recipients->map(fn ($p) => ['role' => $p->role, 'name' => 'Tamar Levi', 'email' => 'tamar.corrected@example.test', 'phone' => $p->phone, 'capacity' => $p->asserted_capacity])->all()];
}

function sdaSnapshot(SignatureRequest $request): string
{
    return json_encode(['request' => DB::table('signature_requests')->where('id', $request->id)->first(),
        'recipients' => DB::table('signature_recipients')->where('request_id', $request->id)->orderBy('id')->get()->all(),
        'events' => DB::table('signature_evidence_events')->orderBy('id')->get()->all(),
        'requests' => SignatureRequest::count()], JSON_THROW_ON_ERROR);
}

function sdaForbidden(callable $action): void
{
    try {
        $action();
        Assert::fail('Protected document access must be denied.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
}

function sdaTerminal(SignatureRequest $request, string $status): SignatureRequest
{
    if ($status === 'cancelled') {
        $request->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    } else {
        $artifact = app(Artifacts::class)->put(file_get_contents(base_path('tests/Fixtures/signatures/demo.pdf')), 'presented', $request->id);
        $request->update(['status' => 'sent', 'sent_at' => now(), 'initial_artifact_id' => $artifact->id, 'current_artifact_id' => $artifact->id]);
        $request->update(['status' => 'finalizing']);
        $request->update(['status' => 'completed', 'completed_at' => now()]);
    }

    return $request->fresh();
}

it('preserves metadata redaction and denies the existing-draft value and explanation editor', function () {
    $user = sdaEmployee();
    $draft = sdaDraft($user);
    $this->actingAs($user)->get('/signatures/requests/'.$draft->id)->assertOk()->assertInertia(fn ($p) => $p
        ->where('request.values', [])->where('request.fields', [])->where('request.pages', [])->where('request.artifacts', [])
        ->where('request.explanation', null)->where('can.prepare', true)->where('can.view_documents', false));
    $this->get('/signatures/requests/'.$draft->id.'/pages/1')->assertForbidden();
    $this->get('/signatures/prepare?draft_id='.$draft->id)->assertForbidden()
        ->assertDontSee('SYNTHETIC-CONFIDENTIAL-FEE-4821')->assertDontSee('SYNTHETIC-EXPLANATION-4821');
});

it('denies both HTTP and service draft updates without changing protected data or evidence', function () {
    $user = sdaEmployee();
    $draft = sdaDraft($user);
    $data = sdaEdit($draft);
    $before = sdaSnapshot($draft);
    $this->actingAs($user)->post('/signatures/requests', $data)->assertForbidden();
    expect(sdaSnapshot($draft))->toBe($before);
    sdaForbidden(fn () => app(Workflow::class)->prepare($user, $data));
    expect(sdaSnapshot($draft))->toBe($before);
});

it('denies HTTP and direct terminal reissue until document access is restored', function (string $status) {
    $user = sdaEmployee();
    $source = sdaTerminal(sdaDraft($user), $status);
    $before = sdaSnapshot($source);
    $this->actingAs($user)->post('/signatures/requests/'.$source->id.'/reissue', ['version' => $source->version, 'reason' => 'Synthetic correction'])->assertForbidden();
    expect(sdaSnapshot($source))->toBe($before);
    sdaForbidden(fn () => app(Workflow::class)->reissue($user, $source->id));
    expect(sdaSnapshot($source))->toBe($before)->and(EvidenceEvent::where('event', 'reissued')->count())->toBe(0);
    $this->get('/signatures/requests/'.$source->id)->assertOk()->assertInertia(fn ($p) => $p->where('can.reissue', false)->where('request.values', []));

    $user->givePermissionTo('signatures.documents.view');
    $this->get('/signatures/requests/'.$source->id)->assertOk()->assertInertia(fn ($p) => $p->where('can.reissue', true));
    $response = $this->post('/signatures/requests/'.$source->id.'/reissue', ['version' => $source->version, 'reason' => 'Synthetic correction'])->assertRedirect();
    $replacement = SignatureRequest::where('replaces_request_id', $source->id)->sole();
    $response->assertRedirect('/signatures/requests/'.$replacement->id);
    expect($replacement->frozen_values['confidential_fee'])->toBe('SYNTHETIC-CONFIDENTIAL-FEE-4821')
        ->and($source->fresh()->frozen_values['confidential_fee'])->toBe('SYNTHETIC-CONFIDENTIAL-FEE-4821')
        ->and(EvidenceEvent::where('request_id', $replacement->id)->where('event', 'reissued')->count())->toBe(1);
    $this->get('/signatures/prepare?draft_id='.$replacement->id)->assertOk()->assertInertia(fn ($p) => $p->where('draft.values.confidential_fee', 'SYNTHETIC-CONFIDENTIAL-FEE-4821'));
})->with(['cancelled', 'completed']);

it('allows authorized draft editing but rejects a save after document permission is revoked', function () {
    $user = sdaEmployee();
    $draft = sdaDraft($user);
    $user->givePermissionTo('signatures.documents.view');
    $this->actingAs($user)->get('/signatures/prepare?draft_id='.$draft->id)->assertOk()->assertInertia(fn ($p) => $p
        ->where('draft.values.confidential_fee', 'SYNTHETIC-CONFIDENTIAL-FEE-4821')
        ->where('draft.explanation.summary', 'SYNTHETIC-EXPLANATION-4821'));
    $data = sdaEdit($draft);
    $user->revokePermissionTo('signatures.documents.view');
    $before = sdaSnapshot($draft);
    $this->post('/signatures/requests', $data)->assertForbidden();
    sdaForbidden(fn () => app(Workflow::class)->prepare($user, $data));
    expect(sdaSnapshot($draft))->toBe($before);
    $user->givePermissionTo('signatures.documents.view');
    $this->post('/signatures/requests', $data)->assertRedirect('/signatures/requests/'.$draft->id);
    expect($draft->fresh()->version)->toBe($draft->version + 1)
        ->and($draft->fresh()->frozen_values['confidential_fee'])->toBe('SYNTHETIC-CONFIDENTIAL-FEE-4821')
        ->and(Recipient::where('request_id', $draft->id)->sole()->name)->toBe('Tamar Levi')
        ->and(EvidenceEvent::where('request_id', $draft->id)->where('event', 'draft_revised')->count())->toBe(1);
});

it('preserves fresh preparation without document-view permission', function () {
    $user = sdaEmployee();
    $draft = sdaDraft($user);
    $data = sdaEdit($draft);
    unset($data['draft_id'], $data['version']);
    $this->actingAs($user)->get('/signatures/prepare?template_version_id='.$draft->template_version_id.'&contact_id='.$draft->contact_id)->assertOk()->assertInertia(fn ($p) => $p->where('draft', null)->where('can.prepare', true)->where('can.view_documents', false)->where('selectedVersion.prefill_values.client_name', 'Yael Shalev'));
    $this->post('/signatures/requests', $data)->assertRedirect();
    $created = SignatureRequest::where('id', '<>', $draft->id)->sole();
    expect($created->frozen_values['confidential_fee'])->toBe('SYNTHETIC-CONFIDENTIAL-FEE-4821')->and($created->status)->toBe('draft')
        ->and($created->frozen_values['client_name'])->toBe('Yael Shalev');
});

it('still requires preparation and parent scope even with document-view permission', function () {
    $owner = sdaEmployee();
    $draft = sdaDraft($owner);
    $stranger = User::factory()->create(['name' => 'Eitan Levi', 'email' => 'eitan.authorization@example.test']);
    $stranger->assignRole('Employee');
    $stranger->givePermissionTo(['signatures.view.all', 'signatures.prepare', 'signatures.documents.view']);
    $this->actingAs($stranger)->get('/signatures/prepare?draft_id='.$draft->id)->assertNotFound();
    sdaForbidden(fn () => app(Workflow::class)->prepare($stranger, sdaEdit($draft)));
    $owner->givePermissionTo('signatures.documents.view');
    $owner->revokePermissionTo('signatures.prepare');
    $this->actingAs($owner)->get('/signatures/prepare?draft_id='.$draft->id)->assertForbidden();
    sdaForbidden(fn () => app(Workflow::class)->prepare($owner, sdaEdit($draft)));
});
