<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Contact;
use Awove\Signatures\Access;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Challenge;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\GuestAccess;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Templates;
use Awove\Signatures\SignaturesModule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->withoutVite();
    $manifest = Installation::manifest();
    $manifest['modules'] = ['signatures'];
    $manifest['capabilities'] = ['sales' => true];
    $path = tempnam(sys_get_temp_dir(), 'signature-staff-');
    file_put_contents($path, json_encode($manifest));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
    $pdf = Mockery::mock(Pdf::class);
    $pdf->shouldReceive('ready')->andReturn(true);
    $pdf->shouldReceive('inspect')->andReturn(['page_count' => 1, 'pages' => [['page' => 1, 'width' => 595, 'height' => 842, 'rotation' => 0]]]);
    $pdf->shouldReceive('preview')->andReturn('synthetic-png');
    $pdf->shouldReceive('render')->andReturnUsing(fn ($bytes) => $bytes);
    app()->instance(Pdf::class, $pdf);
});

afterEach(function () {
    @unlink(config('core.manifest'));
});

function ssActor(): User
{
    $u = User::factory()->create(['name' => 'Noa Cohen']);
    $u->assignRole('Employee');
    $u->givePermissionTo((new SignaturesModule)->permissions());

    return $u;
}

function ssData(array $extra = []): array
{
    return [...['name' => 'הסכם בדיקה בלבד', 'language' => 'he', 'verification_policy' => 'email', 'consent_text' => 'טקסט הדגמה בלבד', 'consent_version' => 'synthetic-1', 'document_type' => 'demo', 'retention_years' => 1, 'roles' => [['key' => 'signer', 'label' => 'חותם', 'order' => 1]], 'fields' => [['key' => 'signature', 'label' => 'חתימה', 'type' => 'signature', 'page' => 1, 'role' => 'signer', 'source' => 'recipient', 'required' => true, 'x' => .1, 'y' => .2, 'width' => .5, 'height' => .1, 'font_size' => 12]]], ...$extra];
}

function ssTemplate(User $u)
{
    return app(Templates::class)->create($u, ssData(), UploadedFile::fake()->createWithContent('synthetic.pdf', '%PDF-SYNTHETIC-ONLY'));
}

function ssRequest(User $u): SignatureRequest
{
    $t = ssTemplate($u);
    $c = Contact::create(['name' => 'Yael Shalev', 'created_by' => $u->id, 'search_key' => 'yaelshalev']);
    $v = $t->currentVersion;

    return SignatureRequest::create(['template_version_id' => $v->id, 'contact_id' => $c->id, 'created_by' => $u->id, 'title' => 'בדיקה סינתטית', 'expires_at' => now()->addDay(), 'frozen_values' => ['private_sender_note' => 'DO-NOT-EXPOSE'], 'frozen_config' => ['fields' => $v->fields, 'roles' => $v->roles, 'policy' => ['method' => 'email'], 'pages' => $v->readiness['pages'], 'consent_text' => $v->consent_text, 'consent_version' => $v->consent_version, 'client_name' => $c->name], 'source_sha256' => $v->artifact->sha256]);
}

it('appends immutable template versions and rejects stale edits while duplicate and archive preserve originals', function () {
    $u = ssActor();
    $t = ssTemplate($u);
    $first = $t->currentVersion;
    $second = app(Templates::class)->version($u, $t, ssData(['base_version_id' => $first->id, 'consent_version' => 'synthetic-2']));
    expect($second->version)->toBe(2)->and($first->fresh()->consent_version)->toBe('synthetic-1')->and($second->artifact_id)->toBe($first->artifact_id)
        ->and(app(Artifacts::class)->read($first->artifact))->toBe('%PDF-SYNTHETIC-ONLY');
    $this->actingAs($u)->post('/signatures/templates/'.$t->id.'/versions', ssData(['base_version_id' => $first->id]))->assertConflict();
    expect(fn () => $first->update(['consent_text' => 'changed']))->toThrow(LogicException::class);
    expect(fn () => DB::transaction(fn () => DB::table('signature_template_versions')->where('id', $first->id)->update(['consent_text' => 'changed'])))->toThrow(QueryException::class);
    $copy = app(Templates::class)->duplicate($u, $t->fresh());
    expect($copy->id)->not->toBe($t->id)->and($copy->currentVersion->version)->toBe(1)->and($copy->currentVersion->artifact_id)->toBe($first->artifact_id);
    app(Templates::class)->archive($u, $t);
    expect($t->fresh()->archived_at)->not->toBeNull()->and(TemplateVersion::where('template_id', $t->id)->count())->toBe(2);
    $this->actingAs($u)->post('/signatures/templates/'.$t->id.'/versions', ssData(['base_version_id' => $second->id]))->assertConflict();
});

it('rejects invalid field assignments unsupported policy retention and unsafe documents', function () {
    $u = ssActor();
    $file = fn () => UploadedFile::fake()->createWithContent('synthetic.pdf', '%PDF-SYNTHETIC-ONLY');
    $bad = ssData();
    $bad['fields'][0]['role'] = 'another-person';
    expect(fn () => app(Templates::class)->create($u, $bad, $file()))->toThrow(ValidationException::class)
        ->and(fn () => app(Templates::class)->create($u, ssData(['document_type' => 'brokerage', 'retention_years' => 1]), $file()))->toThrow(ValidationException::class)
        ->and(fn () => app(Templates::class)->create($u, ssData(['verification_policy' => 'fallback']), $file()))->toThrow(ValidationException::class);
    $pdf = Mockery::mock(Pdf::class);
    $pdf->shouldReceive('inspect')->andThrow(new RuntimeException('malformed'));
    app()->instance(Pdf::class, $pdf);
    expect(fn () => app(Templates::class)->create($u, ssData(), $file()))->toThrow(ValidationException::class);
    expect(TemplateVersion::count())->toBe(0);
});

it('scopes staff tables selectors panels documents and every request action to current parent access', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $stranger = ssActor();
    expect(Access::requests($stranger)->count())->toBe(0);
    $this->actingAs($stranger)->get('/signatures')->assertOk()->assertInertia(fn ($p) => $p->where('table.page.total', 0));
    $this->get('/signatures/identities?type=contacts&q=Yael')->assertOk()->assertJsonCount(0, 'options');
    $this->get('/signatures/identities/contacts/'.$s->contact_id)->assertNotFound();
    $this->get('/signatures/requests/'.$s->id)->assertForbidden();
    $this->get('/signatures/requests/'.$s->id.'/pages/1')->assertForbidden();
    foreach (['send', 'remind', 'cancel', 'reissue', 'retry'] as $action) {
        $this->post('/signatures/requests/'.$s->id.'/'.$action, ['version' => 1, 'reviewed' => true, 'reason' => 'synthetic test'])->assertForbidden();
    }
    $this->post('/signatures/requests/'.$s->id.'/legal-hold', ['version' => 1, 'legal_hold' => true])->assertForbidden();
    expect($s->fresh()->status)->toBe('draft');
});

it('separates document viewing and evidence export from ordinary metadata and audits legal hold changes', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $u->revokePermissionTo(['signatures.documents.view', 'signatures.evidence.export']);
    $this->actingAs($u)->get('/signatures/requests/'.$s->id)->assertOk()->assertInertia(fn ($p) => $p->where('request.fields', [])->where('request.values', [])->where('request.artifacts', [])->where('request.export_url', null));
    $this->get('/signatures/requests/'.$s->id.'/pages/1')->assertForbidden();
    $this->get('/signatures/requests/'.$s->id.'/export')->assertForbidden();
    $this->post('/signatures/requests/'.$s->id.'/send', ['version' => 1, 'reviewed' => false])->assertUnprocessable();
    $this->post('/signatures/requests/'.$s->id.'/legal-hold', ['version' => 1, 'legal_hold' => true])->assertRedirect();
    expect($s->fresh()->legal_hold)->toBeTrue()->and($s->events()->pluck('event')->all())->toBe(['legal_hold_placed']);
    $this->post('/signatures/requests/'.$s->id.'/legal-hold', ['version' => 1, 'legal_hold' => false])->assertConflict();
    expect($s->fresh()->legal_hold)->toBeTrue();
});

it('renders template and preparation contracts and disables every staff entry point with the module', function () {
    $u = ssActor();
    $t = ssTemplate($u);
    $this->actingAs($u)->get('/signatures/templates')->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')->assertInertia(fn ($p) => $p->component('Signatures/Index')->where('mode', 'templates')->where('table.page.total', 1));
    $this->get('/signatures/templates/'.$t->id)->assertOk()->assertInertia(fn ($p) => $p->component('Signatures/Template')->has('version.pages', 1)->where('version.verification_policy', 'email'));
    $this->get('/signatures/prepare?template_version_id='.$t->current_version_id)->assertOk()->assertInertia(fn ($p) => $p->component('Signatures/Prepare')->where('selectedVersion.id', $t->current_version_id));
    $other = ssTemplate($u);
    $this->get('/signatures/templates/'.$t->id.'/versions/'.$other->current_version_id.'/pages/1')->assertNotFound();
    $manifest = Installation::manifest();
    $manifest['modules'] = [];
    file_put_contents(config('core.manifest'), json_encode($manifest));
    foreach (['/signatures', '/signatures/templates', '/signatures/prepare', '/signatures/identities?type=contacts'] as $url) {
        $this->get($url)->assertNotFound();
    }
    expect(TemplateVersion::count())->toBe(2);
});

it('enforces irreversible database lifecycle and freezes sent deadlines provenance and completed documents', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $presented = app(Artifacts::class)->put('%PDF-SYNTHETIC-PRESENTED', 'presented', $s->id);
    $other = ssRequest($u);
    $foreign = app(Artifacts::class)->put('%PDF-SYNTHETIC-OTHER', 'presented', $other->id);
    $mutate = fn (array $values) => DB::transaction(fn () => DB::table('signature_requests')->where('id', $s->id)->update($values));
    expect(fn () => $mutate(['status' => 'completed']))->toThrow(QueryException::class);
    $s->update(['status' => 'sent', 'sent_at' => now(), 'initial_artifact_id' => $presented->id, 'current_artifact_id' => $presented->id]);
    expect(fn () => $mutate(['expires_at' => now()->addMonth()]))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['replaces_request_id' => $other->id]))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['current_artifact_id' => $foreign->id]))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['status' => 'draft']))->toThrow(QueryException::class);
    $s->update(['status' => 'finalizing']);
    $s->update(['status' => 'completed', 'completed_at' => now()]);
    $another = app(Artifacts::class)->put('%PDF-SYNTHETIC-NEW', 'presented', $s->id, revision: 1);
    expect(fn () => $mutate(['status' => 'sent']))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['revision' => 1, 'current_artifact_id' => $another->id]))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('signature_requests')->where('id', $s->id)->delete()))->toThrow(QueryException::class);
    $s->update(['legal_hold' => true]);
    expect($s->fresh()->current_artifact_id)->toBe($presented->id)->and($s->fresh()->legal_hold)->toBeTrue();
});

it('prevents signed recipient rollback and identity or date replacement even through direct queries', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $p = Recipient::create(['request_id' => $s->id, 'role' => 'signer', 'name' => 'Noa Cohen', 'email' => 'noa.synthetic@example.test', 'signing_order' => 1, 'verification_method' => 'email']);
    $a = app(Artifacts::class)->put('%PDF-SYNTHETIC-PRESENTED', 'presented', $s->id);
    $s->update(['status' => 'sent', 'sent_at' => now(), 'initial_artifact_id' => $a->id, 'current_artifact_id' => $a->id]);
    $mutate = fn (array $values) => DB::transaction(fn () => DB::table('signature_recipients')->where('id', $p->id)->update($values));
    expect(fn () => $mutate(['status' => 'signed']))->toThrow(QueryException::class);
    $p->update(['status' => 'invited']);
    $p->update(['status' => 'verified', 'verified_at' => now()]);
    $p->update(['status' => 'invited', 'verified_at' => null]); // A reminder may revoke verification.
    $p->update(['status' => 'verified', 'verified_at' => now()]);
    $p->update(['status' => 'signed', 'signed_at' => now()]);
    expect(fn () => $mutate(['status' => 'invited']))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['email' => 'another.synthetic@example.test']))->toThrow(QueryException::class)
        ->and(fn () => $mutate(['signed_at' => now()->addHour()]))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('signature_recipients')->where('id', $p->id)->delete()))->toThrow(QueryException::class);
    expect($p->fresh()->status)->toBe('signed');
});

it('preloads only an accessible unsent draft into the shared preparation form', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $this->actingAs($u)->get('/signatures/prepare?draft_id='.$s->id)->assertOk()->assertInertia(fn ($p) => $p->component('Signatures/Prepare')->where('draft.id', $s->id)->where('draft.version', 1)->where('draft.title', $s->title)->where('draft.values', [])->where('selectedVersion.id', $s->template_version_id)->where('contact.id', $s->contact_id));
    $this->actingAs(ssActor())->get('/signatures/prepare?draft_id='.$s->id)->assertNotFound();
    $s->update(['status' => 'cancelled']);
    $this->actingAs($u)->get('/signatures/prepare?draft_id='.$s->id)->assertConflict();
});

it('stores canonical field placement and role types after a real multipart-style submission', function () {
    $u = ssActor();
    $data = ssData();
    $data['file'] = UploadedFile::fake()->createWithContent('synthetic.pdf', '%PDF-SYNTHETIC-ONLY');
    $data['roles'][0]['order'] = '1';
    foreach (['page', 'font_size', 'x', 'y', 'width', 'height'] as $key) {
        $data['fields'][0][$key] = (string) $data['fields'][0][$key];
    }
    $data['fields'][0]['required'] = '0';
    $this->actingAs($u)->post('/signatures/templates', $data)->assertRedirect();
    $version = TemplateVersion::firstOrFail();
    expect($version->roles[0]['order'])->toBe(1)
        ->and($version->fields[0]['page'])->toBe(1)
        ->and($version->fields[0]['font_size'])->toBe(12)
        ->and($version->fields[0]['x'])->toBe(.1)
        ->and($version->fields[0]['required'])->toBeFalse();
    $this->get('/signatures/templates/'.$version->template_id)->assertOk()->assertInertia(fn ($p) => $p->where('version.fields.0.page', 1)->where('version.fields.0.required', false)->where('version.roles.0.order', 1));
});

it('keeps retained terminal records readable after the sending retention policy is removed', function () {
    $u = ssActor();
    $s = ssRequest($u);
    $s->update(['status' => 'cancelled']);
    config(['signatures.minimum_retention_years.demo' => null]);
    $this->actingAs($u)->get('/signatures/requests/'.$s->id)->assertOk()->assertInertia(fn ($p) => $p->where('request.status', 'cancelled')->where('request.readiness.can_send', false)->where('request.readiness.issues', []));
});

it('guards restored-access invalidation and revokes replayable credentials without changing retained agreements', function () {
    $u = ssActor();
    $u->update(['email' => 'noa.recovery@example.test']);
    $state = (object) ['active' => false];
    $maintenance = Mockery::mock(MaintenanceMode::class);
    $maintenance->shouldReceive('active')->andReturnUsing(fn () => $state->active);
    app()->instance(MaintenanceMode::class, $maintenance);
    $make = function (bool $accepted = false) use ($u) {
        $s = ssRequest($u);
        $a = app(Artifacts::class)->put('%PDF-SYNTHETIC-RESTORE', 'presented', $s->id);
        $s->update(['status' => 'sent', 'sent_at' => now(), 'initial_artifact_id' => $a->id, 'current_artifact_id' => $a->id]);
        $p = Recipient::create(['request_id' => $s->id, 'role' => 'signer', 'name' => 'Noa Cohen', 'email' => 'noa.signer@example.test', 'signing_order' => 1, 'verification_method' => 'email']);
        $p->update(['status' => 'invited']);
        $p->update(['status' => 'verified', 'verified_at' => now()]);
        $token = bin2hex(random_bytes(32));
        $secret = bin2hex(random_bytes(32));
        $invite = Invitation::create(['request_id' => $s->id, 'recipient_id' => $p->id, 'purpose' => 'signing', 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $session = SigningSession::create(['request_id' => $s->id, 'recipient_id' => $p->id, 'invitation_id' => $invite->id, 'purpose' => 'signing', 'token_hash' => hash('sha256', $secret), 'request_version' => 1, 'document_sha256' => $a->sha256, 'expires_at' => now()->addMinutes(20), 'verified_at' => now(), 'verification_method' => 'email']);
        $hmac = fn ($value) => hash_hmac('sha256', 'base-signatures:'.$value, (string) config('app.key'));
        $challenge = Challenge::create(['request_id' => $s->id, 'recipient_id' => $p->id, 'session_id' => $session->id, 'method' => 'email', 'destination_hash' => $hmac($p->email), 'code_hmac' => $hmac($session->id.':123456'), 'binding_hash' => $hmac($session->id.':'.$s->id.':'.$a->sha256), 'expires_at' => now()->addMinutes(5)]);
        foreach (['pending', 'retry', 'sending'] as $status) {
            Delivery::create(['request_id' => $s->id, 'recipient_id' => $p->id, 'kind' => 'verification', 'status' => $status, 'idempotency_key' => hash('sha256', $s->id.$status), 'secret_payload' => ['code' => '123456'], 'payload' => ['challenge_id' => $challenge->id], 'lease_token' => str_repeat('a', 64), 'lease_expires_at' => now()->addMinute()]);
        }
        if ($accepted) {
            Acceptance::create(['request_id' => $s->id, 'recipient_id' => $p->id, 'artifact_id' => $a->id, 'session_id' => $session->id, 'challenge_id' => $challenge->id, 'document_sha256' => $a->sha256, 'fields' => ['signature' => 'Noa Cohen'], 'consent_text' => 'Synthetic recovery test only', 'consent_version' => 'recovery-1', 'verification_method' => 'email', 'accepted_at' => now(), 'receipt' => ['synthetic' => true], 'seal' => 'synthetic-only', 'key_id' => 'synthetic-only']);
            $p->update(['status' => 'signed', 'signed_at' => now()]);
            $s->update(['status' => 'finalizing']);
        }

        return compact('s', 'a', 'p', 'invite', 'session', 'token', 'secret');
    };
    $active = $make();
    $retained = $make(true);
    $hashes = DB::table('signature_artifacts')->orderBy('id')->pluck('sha256', 'id')->all();
    $guest = app(GuestAccess::class);
    expect($guest->resolve($active['session']->id.'.'.$active['secret'], true)->id)->toBe($active['session']->id);
    $arguments = ['--confirm-installation' => config('core.installation'), '--actor' => $u->email];
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed(); // Not in maintenance.
    $state->active = true;
    $this->artisan('signatures:invalidate-restored-access', [...$arguments, '--confirm-installation' => 'wrong-installation'])->assertFailed();
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed(); // Employee is not an administrator.
    $u->assignRole('Administrator');
    $u->forceFill(['active' => false])->save();
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed();
    $u->forceFill(['active' => true, 'email_verified_at' => null])->save();
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed();
    $u->forceFill(['email_verified_at' => now()])->save();
    $u->revokePermissionTo('signatures.settings');
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed();
    $u->givePermissionTo('signatures.settings');
    $admin = Role::findByName('Administrator');
    $admin->revokePermissionTo('settings.manage');
    $this->artisan('signatures:invalidate-restored-access', $arguments)->assertFailed();
    $admin->givePermissionTo('settings.manage');
    expect($active['invite']->fresh()->revoked_at)->toBeNull()->and($active['session']->fresh()->revoked_at)->toBeNull();
    $manifest = Installation::manifest();
    $manifest['modules'] = [];
    file_put_contents(config('core.manifest'), json_encode($manifest));
    $this->artisan('signatures:invalidate-restored-access', $arguments)->expectsOutputToContain('"affected_requests":2')->assertSuccessful();
    expect(DB::table('signature_invitations')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('signature_sessions')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('signature_challenges')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('signature_deliveries')->where('status', '<>', 'suppressed')->count())->toBe(0)
        ->and(DB::table('signature_deliveries')->whereNotNull('secret_payload')->count())->toBe(0)
        ->and(DB::table('signature_deliveries')->whereNotNull('lease_token')->count())->toBe(0)
        ->and(DB::table('signature_evidence_events')->where('event', 'auth_reset_after_restore')->count())->toBe(2)
        ->and(DB::table('signature_artifacts')->orderBy('id')->pluck('sha256', 'id')->all())->toBe($hashes)
        ->and(Acceptance::count())->toBe(1)
        ->and($active['s']->fresh()->status)->toBe('sent')->and($retained['s']->fresh()->status)->toBe('finalizing');
    $this->artisan('signatures:invalidate-restored-access', $arguments)->expectsOutputToContain('"affected_requests":0')->assertSuccessful();
    expect(DB::table('signature_evidence_events')->where('event', 'auth_reset_after_restore')->count())->toBe(2);
    $manifest['modules'] = ['signatures'];
    file_put_contents(config('core.manifest'), json_encode($manifest));
    foreach ([fn () => $guest->resolve($active['session']->id.'.'.$active['secret'], true), fn () => $guest->exchange($active['invite']->id, $active['token']), fn () => $guest->verify($active['session'], '123456')] as $replay) {
        expect($replay)->toThrow(HttpException::class);
    }
});
