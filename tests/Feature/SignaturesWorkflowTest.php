<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Contact;
use Awove\Core\Modules;
use Awove\Signatures\Access;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\Challenge;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Deliveries;
use Awove\Signatures\Services\Evidence;
use Awove\Signatures\Services\Exports;
use Awove\Signatures\Services\Fields;
use Awove\Signatures\Services\Finalization;
use Awove\Signatures\Services\GuestAccess;
use Awove\Signatures\Services\MailGateway;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Workflow;
use Awove\Signatures\SignatureNotices;
use Awove\Signatures\SignaturesModule;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->withoutVite();
    $manifest = Installation::manifest();
    $manifest['modules'] = ['signatures'];
    $manifest['capabilities'] = ['sales' => true];
    $manifest['locale'] = 'he';
    $manifest['timezone'] = 'Asia/Jerusalem';
    $path = tempnam(sys_get_temp_dir(), 'signature-manifest-');
    file_put_contents($path, json_encode($manifest));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
    Queue::fake();
    $dir = sys_get_temp_dir().'/signature-test-key-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    file_put_contents($dir.'/key.json', json_encode(['schema' => 1, 'key_id' => 'synthetic-key', 'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)), 'public_key' => base64_encode($public)]));
    chmod($dir.'/key.json', 0600);
    config(['signatures.seal_key_path' => $dir.'/key.json', 'signatures.seal_public_fingerprint' => hash('sha256', $public)]);
    $GLOBALS['signature_key_dir'] = $dir;
    $GLOBALS['signature_mail'] = [];
    $pdf = Mockery::mock(Pdf::class);
    $pdf->shouldReceive('ready')->andReturn(true);
    $pdf->shouldReceive('preflight')->andReturn(['ready' => true, 'renderer' => 'synthetic-test-only']);
    $pdf->shouldReceive('render')->andReturnUsing(fn ($bytes, $fields, $values) => $bytes."\n% synthetic overlay ".json_encode($values));
    app()->instance(Pdf::class, $pdf);
    $mail = Mockery::mock(MailGateway::class);
    $mail->shouldReceive('configured')->andReturn(true);
    $mail->shouldReceive('send')->andReturnUsing(function ($to, $subject, $html, $key) {
        $GLOBALS['signature_mail'][] = compact('to', 'subject', 'html', 'key');

        return ['provider' => 'synthetic-memory', 'id' => 'memory-'.count($GLOBALS['signature_mail'])];
    });
    app()->instance(MailGateway::class, $mail);
});

afterEach(function () {
    @unlink(config('core.manifest'));
    @unlink($GLOBALS['signature_key_dir'].'/key.json');
    @rmdir($GLOBALS['signature_key_dir']);
    unset($GLOBALS['signature_mail'], $GLOBALS['signature_key_dir']);
});

function sgOwner(): User
{
    $u = User::factory()->create(['name' => 'Noa Cohen']);
    $u->assignRole('Employee');
    $u->givePermissionTo((new SignaturesModule)->permissions());

    return $u;
}

function sgTemplate(User $u, int $signers = 2, string $method = 'email'): TemplateVersion
{
    $t = Template::create(['name' => 'הסכם הדגמה בלבד', 'language' => 'he', 'created_by' => $u->id]);
    $a = app(Artifacts::class)->put("%PDF-1.4\n% Synthetic field-ownership fixture\n%%EOF", 'template', templateId: $t->id);
    $roles = [];
    $fields = [['key' => 'client_name', 'label' => 'שם לקוח', 'type' => 'text', 'source' => 'contact.name', 'role' => null, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .1, 'width' => .6, 'height' => .05, 'font_size' => 12]];
    for ($i = 1; $i <= $signers; $i++) {
        $roles[] = ['key' => 'signer'.$i, 'label' => 'חותם '.$i, 'order' => $i];
        $fields[] = ['key' => 'signature'.$i, 'label' => 'חתימה '.$i, 'type' => 'signature', 'source' => 'recipient', 'role' => 'signer'.$i, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .2 + $i * .15, 'width' => .6, 'height' => .08, 'font_size' => 12];
    }
    $v = TemplateVersion::create(['template_id' => $t->id, 'version' => 1, 'artifact_id' => $a->id, 'fields' => $fields, 'roles' => $roles, 'policy' => ['method' => $method, 'reminders' => true],
        'consent_text' => 'TEST ONLY — טקסט הדגמה בלבד', 'consent_version' => 'demo-v1', 'document_type' => 'demo', 'language' => 'he', 'readiness' => ['pages' => [['page' => 1, 'width' => 595, 'height' => 842, 'rotation' => 0]]], 'retention_years' => 1, 'created_by' => $u->id]);
    $t->update(['version' => 1, 'current_version_id' => $v->id]);

    return $v;
}

function sgPrepare(User $u, ?TemplateVersion $v = null): SignatureRequest
{
    $v ??= sgTemplate($u);
    $contact = Contact::create(['name' => 'Yael Shalev', 'email' => 'yael.signature@example.test', 'phone' => '+972505550101', 'created_by' => $u->id, 'search_key' => 'yaelshalev']);
    $people = array_map(fn ($r) => ['role' => $r['key'], 'name' => $r['order'] === 1 ? 'Yael Shalev' : 'Eitan Levi', 'email' => 'signer'.$r['order'].'@example.test', 'phone' => '+97250555010'.$r['order'], 'capacity' => 'Synthetic individual'], $v->roles);

    return app(Workflow::class)->prepare($u, ['template_version_id' => $v->id, 'contact_id' => $contact->id, 'values' => [], 'recipients' => $people]);
}

function sgOpen(SignatureRequest $r, int $order = 1, string $kind = 'invitation'): array
{
    $person = Recipient::where('request_id', $r->id)->where('signing_order', $order)->firstOrFail();
    $delivery = Delivery::where('recipient_id', $person->id)->where('kind', $kind)->latest('created_at')->firstOrFail();
    app(Deliveries::class)->deliver($delivery->id);
    $mail = end($GLOBALS['signature_mail']);
    preg_match('~href="([^\"]+)"~', $mail['html'], $match);
    $url = html_entity_decode($match[1]);
    $id = basename(parse_url($url, PHP_URL_PATH));
    $secret = parse_url($url, PHP_URL_FRAGMENT);

    return app(GuestAccess::class)->exchange($id, $secret);
}

function sgVerify(SigningSession $session): SigningSession
{
    $c = app(GuestAccess::class)->challenge($session);
    $d = Delivery::where('payload->challenge_id', $c->id)->firstOrFail();
    app(Deliveries::class)->deliver($d->id);
    $mail = end($GLOBALS['signature_mail']);
    preg_match('~<strong>([0-9]{6})</strong>~', $mail['html'], $match);
    app(GuestAccess::class)->verify($session, $match[1]);

    return $session->fresh();
}

function sgSign(SigningSession $s, int $order = 1): Acceptance
{
    return app(Workflow::class)->accept($s, ['values' => ['signature'.$order => $order === 1 ? 'Yael Shalev' : 'Eitan Levi'], 'consent' => '1', 'document_sha256' => $s->document_sha256], ['ip' => '127.0.0.1', 'user_agent' => 'Synthetic test']);
}

it('freezes terms, verifies each signer, preserves sequential revisions and exports verifiable individual evidence', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $r->refresh();
    $first = Artifact::findOrFail($r->current_artifact_id);
    Contact::whereKey($r->contact_id)->update(['name' => 'Changed after sending']);
    expect($r->fresh()->frozen_values['client_name'])->toBe('Yael Shalev');
    $one = sgVerify(sgOpen($r)['session']);
    $a = app(Workflow::class)->accept($one, ['values' => ['signature1' => [[0.0, 1.0], [0.35, 0.5]]], 'consent' => '1', 'document_sha256' => $one->document_sha256]);
    expect(sgSign($one)->id)->toBe($a->id)->and(Acceptance::count())->toBe(1);
    expect(Recipient::where('request_id', $r->id)->where('signing_order', 2)->first()->status)->toBe('waiting');
    app(Finalization::class)->advance($r->id);
    $r->refresh();
    expect($r->revision)->toBe(1)->and($r->status)->toBe('in_progress')->and($a->document_sha256)->toBe($first->sha256);
    $two = sgVerify(sgOpen($r, 2)['session']);
    expect($two->document_sha256)->not->toBe($one->document_sha256);
    sgSign($two, 2);
    app(Finalization::class)->advance($r->id);
    $r->refresh();
    expect($r->status)->toBe('completed')->and(Acceptance::count())->toBe(2)->and($r->retention_until->year)->toBe(now()->addYear()->year);
    Illuminate\Support\Facades\DB::transaction(fn () => app(Evidence::class)->append($r, 'synthetic_review', [], $two->recipient_id, $u->id, ['ip' => '127.0.0.1']));
    $files = app(Exports::class)->files($u, $r);
    expect($files)->toHaveKeys(['manifest.json', 'seal.json', 'final-2.pdf', 'evidence-2.json', 'acceptance-1-2.json', 'acceptance-2-2.json', 'supplement.json', 'supplement-seal.json']);
    $later = collect(json_decode($files['supplement.json'], true)['events'])->firstWhere('event', 'synthetic_review');
    expect($later['recipient_id'])->toBe($two->recipient_id)->and($later['actor_id'])->toBe($u->id)->and($later['technical_context'])->toBe(['ip' => '127.0.0.1']);
    $dir = sys_get_temp_dir().'/signature-export-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    try {
        $zipBytes = $this->actingAs($u)->get('/signatures/requests/'.$r->id.'/export')->assertOk()->streamedContent();
        file_put_contents($dir.'/agreement.zip', $zipBytes);
        $zip = new ZipArchive;
        expect($zip->open($dir.'/agreement.zip'))->toBeTrue();
        expect($zip->getFromName('final-2.pdf'))->toBe($files['final-2.pdf']);
        expect($zip->getFromName('manifest.json'))->toBe($files['manifest.json']);
        $zip->close();
        foreach ($files as $name => $bytes) {
            file_put_contents($dir.'/'.$name, $bytes);
        }
        $verify = new Process([PHP_BINARY, base_path('packages/awove/signatures/tools/verify-export.php'), $dir, config('signatures.seal_public_fingerprint')]);
        $verify->run();
        expect($verify->isSuccessful())->toBeTrue($verify->getErrorOutput());
        file_put_contents($dir.'/final-2.pdf', 'ALTERED');
        $verify->run();
        expect($verify->isSuccessful())->toBeFalse();
    } finally {
        foreach (glob($dir.'/*') as $path) {
            unlink($path);
        } rmdir($dir);
    }
    $this->travel(61)->seconds();
    $copy = sgVerify(sgOpen($r, 1, 'copy')['session']);
    expect($copy->purpose)->toBe('copy');
    expect(fn () => sgSign($copy))->toThrow(HttpException::class);
    expect(fn () => app(GuestAccess::class)->valid($one, true))->toThrow(HttpException::class);
    $artifactCount = Artifact::count();
    $this->actingAs($u)->post('/signatures/requests/'.$r->id.'/copy', ['version' => $r->fresh()->version, 'recipient_id' => $copy->recipient_id])->assertRedirect();
    expect(fn () => app(GuestAccess::class)->valid($copy, true))->toThrow(HttpException::class);
    $this->travel(61)->seconds();
    $newCopy = sgVerify(sgOpen($r, 1, 'copy')['session']);
    expect($newCopy->purpose)->toBe('copy')->and(Acceptance::count())->toBe(2)->and(Artifact::count())->toBe($artifactCount)->and($r->fresh()->status)->toBe('completed');
    $u->assignRole('Administrator');
    $m = Installation::manifest();
    $m['modules'] = [];
    file_put_contents(config('core.manifest'), json_encode($m));
    expect(fn () => app(Exports::class)->files($u, $r))->toThrow(HttpException::class);
    expect(app(Exports::class)->files($u, $r, true))->toHaveKey('final-2.pdf');
    config(['signatures.seal_key_path' => null]);
    $recovery = app(Exports::class)->files($u, $r, true);
    expect($recovery)->toHaveKeys(['manifest.json', 'seal.json', 'final-2.pdf', 'export-notice.txt'])->not->toHaveKey('supplement.json');
    expect($recovery['manifest.json'])->toBe($files['manifest.json']);
});

it('requires explicit consent and rejects shared or other-signer fields without an acceptance', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgVerify(sgOpen($r)['session']);
    foreach ([['client_name' => 'forged'], ['signature2' => 'wrong person'], []] as $values) {
        expect(fn () => app(Workflow::class)->accept($s, ['values' => $values, 'consent' => '1', 'document_sha256' => $s->document_sha256]))->toThrow(ValidationException::class);
    }
    expect(fn () => app(Workflow::class)->accept($s, ['values' => ['signature1' => 'Yael'], 'consent' => '0', 'document_sha256' => $s->document_sha256]))->toThrow(ValidationException::class);
    expect(Acceptance::count())->toBe(0);
});

it('commits failed OTP attempt counts and refuses exhausted, replayed and expired codes', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgOpen($r)['session'];
    $c = app(GuestAccess::class)->challenge($s);
    for ($i = 0; $i < 6; $i++) {
        expect(fn () => app(GuestAccess::class)->verify($s, '000000'))->toThrow(ValidationException::class);
    }
    expect($c->fresh()->attempts)->toBe(5)->and($s->fresh()->verified_at)->toBeNull();
    $this->travel(61)->seconds();
    $verified = sgVerify($s);
    expect($verified->verified_at)->not->toBeNull();
    expect(fn () => app(GuestAccess::class)->verify($verified, '000000'))->toThrow(ValidationException::class);
    $this->travel(21)->minutes();
    expect(fn () => app(GuestAccess::class)->valid($s, true))->toThrow(HttpException::class);
});

it('blocks SMS without a real configured provider and never falls back to email', function () {
    $u = sgOwner();
    $r = sgPrepare($u, sgTemplate($u, 1, 'sms'));
    expect(app(Workflow::class)->issues($r))->toContain(__('The required SMS provider is not configured. Email is not a fallback.'));
    expect(fn () => app(Workflow::class)->send($u, $r->id))->toThrow(ValidationException::class);
    expect(Invitation::count())->toBe(0)->and(Delivery::count())->toBe(0)->and($r->fresh()->status)->toBe('draft');
});

it('never accepts, exchanges or exposes a document through GET or HEAD', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    app(Deliveries::class)->deliver(Delivery::sole()->id);
    $invite = Invitation::sole();
    $this->get('/sign/invitation/'.$invite->id)->assertOk()->assertDontSee('Yael Shalev')->assertDontSee('auth');
    $this->call('HEAD', '/sign/invitation/'.$invite->id)->assertOk();
    $this->get('/sign/document')->assertForbidden();
    $this->get('/sign/accept')->assertMethodNotAllowed();
    expect($invite->fresh()->exchanged_at)->toBeNull()->and(SigningSession::count())->toBe(0)->and(Acceptance::count())->toBe(0);
});

it('cancels a partially signed request without losing evidence and suppresses stale mail jobs', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgVerify(sgOpen($r)['session']);
    sgSign($s);
    app(Finalization::class)->advance($r->id);
    $pending = Delivery::where('kind', 'invitation')->where('status', 'pending')->sole();
    app(Workflow::class)->stop($u, $r->id, 'cancelled', 'Synthetic correction');
    app(Deliveries::class)->deliver($pending->id);
    expect(Acceptance::count())->toBe(1)->and($pending->fresh()->status)->toBe('suppressed')->and($r->fresh()->status)->toBe('cancelled');
    expect(fn () => app(GuestAccess::class)->valid($s, true))->toThrow(HttpException::class);
    $replacement = app(Workflow::class)->reissue($u, $r->id);
    expect($replacement->replaces_request_id)->toBe($r->id)->and($replacement->status)->toBe('draft');
});

it('rotates invitations on reminders and rejects an old verified session', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgVerify(sgOpen($r)['session']);
    $this->travel(61)->seconds();
    app(Workflow::class)->remind($u, $r->id);
    expect(fn () => app(GuestAccess::class)->valid($s, true))->toThrow(HttpException::class);
    expect(Acceptance::count())->toBe(0)->and(Delivery::where('kind', 'reminder')->count())->toBe(1);
});

it('enforces module enablement and parent/client scope for staff and guest operations', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    $stranger = sgOwner();
    $stranger->revokePermissionTo('signatures.view.all');
    expect(Access::requests($stranger)->count())->toBe(0);
    expect(fn () => Access::authorize($stranger, 'documents.view', $r))->toThrow(HttpException::class);
    app(Workflow::class)->send($u, $r->id);
    $s = sgOpen($r)['session'];
    $m = Installation::manifest();
    $m['modules'] = [];
    file_put_contents(config('core.manifest'), json_encode($m));
    expect(app(Modules::class)->enabled('signatures'))->toBeFalse();
    expect(fn () => app(GuestAccess::class)->valid($s))->toThrow(HttpException::class);
    expect(fn () => app(Workflow::class)->remind($u, $r->id))->toThrow(HttpException::class);
    expect(SignatureRequest::count())->toBe(1)->and(Artifact::count())->toBeGreaterThan(1);
});

it('keeps acceptance after failed revision generation and safely resumes without signing again', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgVerify(sgOpen($r)['session']);
    sgSign($s);
    $broken = Mockery::mock(Pdf::class);
    $broken->shouldReceive('preflight')->andReturn(['ready' => true, 'renderer' => 'synthetic-test-only']);
    $broken->shouldReceive('render')->andThrow(new RuntimeException('synthetic disk/process outage'));
    app()->instance(Pdf::class, $broken);
    app(Finalization::class)->advance($r->id);
    app(Finalization::class)->advance($r->id);
    expect($r->fresh()->last_error_code)->toBe('FINALIZATION_RETRY_REQUIRED')->and(Acceptance::count())->toBe(1);
    expect(EvidenceEvent::where('request_id', $r->id)->where('event', 'finalization_failed')->count())->toBe(1);
    $fixed = Mockery::mock(Pdf::class);
    $fixed->shouldReceive('preflight')->andReturn(['ready' => true, 'renderer' => 'synthetic-test-only']);
    $fixed->shouldReceive('render')->andReturnUsing(fn ($bytes, $f, $v) => $bytes."\n% resumed ".json_encode($v));
    app()->instance(Pdf::class, $fixed);
    app(Finalization::class)->advance($r->id);
    expect($r->fresh()->last_error_code)->toBeNull()->and(Recipient::where('request_id', $r->id)->where('signing_order', 2)->first()->status)->toBe('invited')->and(Acceptance::count())->toBe(1);
});

it('validates normalized placement, field ownership, overflow prerequisites and executable input rejection', function () {
    $u = sgOwner();
    $v = sgTemplate($u, 1);
    $field = $v->fields[1];
    expect(fn () => app(Fields::class)->schema([[...$field, 'x' => .9, 'width' => .2]], $v->roles, [['page' => 1]]))->toThrow(ValidationException::class);
    expect(fn () => app(Fields::class)->values([$field], ['signature1' => '<svg onload=alert(1)>'], 'signer1'))->toThrow(ValidationException::class);
    expect(fn () => app(Fields::class)->values([$field], ['signature1' => [[0, 0], [1.1, 1]]], 'signer1'))->toThrow(ValidationException::class);
    expect(fn () => $v->update(['consent_text' => 'forged']))->toThrow(LogicException::class);
});

it('retains failed delivery state and retries a committed identical invitation without duplicate access', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $d = Delivery::sole();
    $mail = Mockery::mock(MailGateway::class);
    $mail->shouldReceive('send')->once()->andThrow(new RuntimeException('DO-NOT-LOG synthetic secret body'));
    app()->instance(MailGateway::class, $mail);
    app(Deliveries::class)->deliver($d->id);
    expect($d->fresh()->status)->toBe('retry')->and($d->fresh()->last_error_code)->toBe('DELIVERY_PROVIDER_FAILED')->and(Invitation::count())->toBe(1);
    $invitationId = $d->fresh()->invitation_id;
    $raw = DB::table('signature_deliveries')->where('id', $d->id)->value('secret_payload');
    expect($raw)->not->toContain($d->fresh()->secret_payload['token'])->and(json_encode($d->fresh()->toArray()))->not->toContain('DO-NOT-LOG');
    $this->travel(3)->minutes();
    $fixed = Mockery::mock(MailGateway::class);
    $fixed->shouldReceive('send')->once()->andReturn(['provider' => 'synthetic-memory', 'id' => 'recovered']);
    app()->instance(MailGateway::class, $fixed);
    app(Deliveries::class)->deliver($d->id);
    app(Deliveries::class)->deliver($d->id);
    expect($d->fresh()->status)->toBe('accepted')->and($d->fresh()->invitation_id)->toBe($invitationId)->and(Invitation::count())->toBe(1)->and($d->fresh()->secret_payload)->toBe([]);
});

it('suppresses an older unsent invitation when a reminder rotates access', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $old = Delivery::sole();
    $this->travel(61)->seconds();
    app(Workflow::class)->remind($u, $r->id);
    app(Deliveries::class)->deliver($old->id);
    expect($old->fresh()->status)->toBe('suppressed')->and(Invitation::count())->toBe(0)->and($GLOBALS['signature_mail'])->toBe([]);
});

it('ends expired requests before accepting and keeps partial acceptance retention', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $s = sgVerify(sgOpen($r)['session']);
    sgSign($s);
    app(Finalization::class)->advance($r->id);
    $this->travel(8)->days();
    app(Workflow::class)->stop(null, $r->id, 'expired');
    expect($r->fresh()->status)->toBe('expired')->and($r->fresh()->retention_until)->not->toBeNull()->and(Acceptance::count())->toBe(1);
    expect(fn () => app(GuestAccess::class)->valid($s, true))->toThrow(HttpException::class);
});

it('authenticates and deduplicates delivery webhooks without changing signing status', function () {
    $u = sgOwner();
    $r = sgPrepare($u);
    app(Workflow::class)->send($u, $r->id);
    $d = Delivery::sole();
    $d->update(['provider' => 'resend', 'provider_message_id' => 'synthetic-provider-id', 'status' => 'accepted']);
    $secret = random_bytes(32);
    config(['signatures.resend_webhook_secret' => 'whsec_'.base64_encode($secret)]);
    $body = json_encode(['type' => 'email.delivered', 'data' => ['email_id' => 'synthetic-provider-id']]);
    $id = 'synthetic-event';
    $ts = (string) time();
    $headers = ['Content-Type' => 'application/json', 'svix-id' => $id, 'svix-timestamp' => $ts, 'svix-signature' => 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$ts.'.'.$body, $secret, true))];
    $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();
    $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();
    expect($d->fresh()->status)->toBe('delivered')->and($r->fresh()->status)->toBe('sent')->and(EvidenceEvent::where('event', 'delivery_delivered')->count())->toBe(1);
    $bounceBody = json_encode(['type' => 'email.bounced', 'data' => ['email_id' => 'synthetic-provider-id']]);
    $bounceId = 'synthetic-bounce';
    $bounceHeaders = [...$headers, 'svix-id' => $bounceId, 'svix-signature' => 'v1,'.base64_encode(hash_hmac('sha256', $bounceId.'.'.$ts.'.'.$bounceBody, $secret, true))];
    $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($bounceHeaders), $bounceBody)->assertNoContent();
    $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($bounceHeaders), $bounceBody)->assertNoContent();
    $bounce = EvidenceEvent::where('event', 'delivery_bounced')->sole();
    $notice = app(SignatureNotices::class)->current($bounce->id, $u->id);
    expect($d->fresh()->status)->toBe('bounced')->and($r->fresh()->status)->toBe('sent')
        ->and($notice)->not->toBeNull()->and($notice['title'])->toContain(__('Signing delivery failed'));
    $headers['svix-signature'] = 'v1,invalid';
    $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertForbidden();
});

it('edits only unsent drafts and records an explanation as a server-attributed assertion', function () {
    $u = sgOwner();
    $r = sgPrepare($u, sgTemplate($u, 1));
    $p = Recipient::where('request_id', $r->id)->sole();
    $data = ['draft_id' => $r->id, 'version' => $r->version, 'template_version_id' => $r->template_version_id, 'contact_id' => $r->contact_id, 'values' => [],
        'recipients' => [['role' => $p->role, 'name' => 'Tamar Levi', 'email' => 'tamar.signature@example.test', 'phone' => $p->phone, 'capacity' => $p->asserted_capacity]],
        'explanation' => ['performed_at' => now()->subMinutes(5)->utc()->toIso8601String(), 'method' => 'phone', 'language' => 'Hebrew', 'summary' => 'Synthetic explanation already performed.', 'asserted_by_id' => 999]];
    $edited = app(Workflow::class)->prepare($u, $data);
    expect($edited->id)->toBe($r->id)->and($edited->version)->toBe(2)->and(Recipient::where('request_id', $r->id)->sole()->name)->toBe('Tamar Levi');
    expect($edited->frozen_config['explanation']['asserted_by_id'])->toBe($u->id)->and($edited->frozen_config['explanation']['summary'])->toBe('Synthetic explanation already performed.');
    expect(fn () => app(Workflow::class)->prepare($u, $data))->toThrow(HttpException::class);
    app(Workflow::class)->send($u, $r->id);
    expect(fn () => app(Workflow::class)->prepare($u, [...$data, 'version' => $edited->fresh()->version]))->toThrow(HttpException::class);
});

it('suppresses a reminder when its actual initiating actor loses remind authority', function () {
    $sender = sgOwner();
    $r = sgPrepare($sender, sgTemplate($sender, 1));
    app(Workflow::class)->send($sender, $r->id);
    $actor = sgOwner();
    $actor->givePermissionTo('identities.view.all');
    $actor->revokePermissionTo('signatures.send');
    $this->travel(61)->seconds();
    app(Workflow::class)->remind($actor, $r->id);
    $reminder = Delivery::where('request_id', $r->id)->where('kind', 'reminder')->sole();
    expect($reminder->payload['actor_id'])->toBe($actor->id)
        ->and($reminder->payload['authorization_ability'])->toBe('remind')
        ->and($actor->can('signatures.send'))->toBeFalse()->and($sender->can('signatures.send'))->toBeTrue();
    $actor->revokePermissionTo('signatures.remind');
    $before = count($GLOBALS['signature_mail']);
    app(Deliveries::class)->deliver($reminder->id);
    expect($reminder->fresh()->status)->toBe('suppressed')
        ->and(count($GLOBALS['signature_mail']))->toBe($before)
        ->and($reminder->fresh()->secret_payload)->toBe([]);
});

it('inherits reminder authority for verification without requiring send and rechecks it before OTP delivery', function () {
    $sender = sgOwner();
    $r = sgPrepare($sender, sgTemplate($sender, 1));
    app(Workflow::class)->send($sender, $r->id);
    $actor = sgOwner();
    $actor->givePermissionTo('identities.view.all');
    $actor->revokePermissionTo('signatures.send');
    $this->travel(61)->seconds();
    app(Workflow::class)->remind($actor, $r->id);
    $session = sgOpen($r, 1, 'reminder')['session'];
    $origin = Delivery::where('request_id', $r->id)->where('kind', 'reminder')->sole();
    expect($origin->status)->toBe('accepted');
    $first = app(GuestAccess::class)->challenge($session);
    $otp = Delivery::where('payload->challenge_id', $first->id)->sole();
    expect($otp->payload['actor_id'])->toBe($actor->id)
        ->and($otp->payload['authorization_ability'])->toBe('remind')
        ->and($otp->payload['origin_delivery_id'])->toBe($origin->id);
    app(Deliveries::class)->deliver($otp->id);
    expect($otp->fresh()->status)->toBe('accepted');
    $this->travel(61)->seconds();
    $next = app(GuestAccess::class)->challenge($session);
    $pending = Delivery::where('payload->challenge_id', $next->id)->sole();
    $actor->revokePermissionTo('signatures.remind');
    $before = count($GLOBALS['signature_mail']);
    app(Deliveries::class)->deliver($pending->id);
    expect($pending->fresh()->status)->toBe('suppressed')
        ->and(count($GLOBALS['signature_mail']))->toBe($before)
        ->and($pending->fresh()->payload['authorization_ability'])->toBe('remind');
});

it('retains the replacement completed-copy actor and checks send plus document access on its descendants', function () {
    $sender = sgOwner();
    $r = sgPrepare($sender, sgTemplate($sender, 1));
    app(Workflow::class)->send($sender, $r->id);
    sgSign(sgVerify(sgOpen($r)['session']));
    app(Finalization::class)->advance($r->id);
    expect($r->fresh()->status)->toBe('completed');
    $recipient = Recipient::where('request_id', $r->id)->sole();
    $actor = sgOwner();
    $actor->givePermissionTo('identities.view.all');
    $this->travel(61)->seconds();
    app(Workflow::class)->resendCopy($actor, $r->id, $recipient->id);
    $copy = Delivery::where('request_id', $r->id)->where('kind', 'copy')->latest('created_at')->firstOrFail();
    expect($copy->payload['actor_id'])->toBe($actor->id)->and($copy->payload['authorization_ability'])->toBe('send');
    $actor->revokePermissionTo('signatures.send');
    $before = count($GLOBALS['signature_mail']);
    app(Deliveries::class)->deliver($copy->id);
    expect($copy->fresh()->status)->toBe('suppressed')->and(count($GLOBALS['signature_mail']))->toBe($before);
    $actor->givePermissionTo('signatures.send');
    $this->travel(61)->seconds();
    app(Workflow::class)->resendCopy($actor, $r->id, $recipient->id);
    $session = sgOpen($r, 1, 'copy')['session'];
    $origin = Delivery::where('invitation_id', $session->invitation_id)->sole();
    expect($origin->payload['actor_id'])->toBe($actor->id)->and($origin->status)->toBe('accepted');
    $challenge = app(GuestAccess::class)->challenge($session);
    $otp = Delivery::where('payload->challenge_id', $challenge->id)->sole();
    expect($otp->payload['actor_id'])->toBe($actor->id)
        ->and($otp->payload['authorization_ability'])->toBe('send')
        ->and($otp->payload['origin_delivery_id'])->toBe($origin->id);
    $actor->revokePermissionTo('signatures.documents.view');
    $before = count($GLOBALS['signature_mail']);
    app(Deliveries::class)->deliver($otp->id);
    expect($otp->fresh()->status)->toBe('suppressed')->and(count($GLOBALS['signature_mail']))->toBe($before)
        ->and($r->fresh()->status)->toBe('completed')->and(Acceptance::where('request_id', $r->id)->count())->toBe(1);
});

it('binds every guest action and document to its displayed session across tabs with identical PDFs', function () {
    $u = sgOwner();
    $template = sgTemplate($u, 1);
    $a = sgPrepare($u, $template);
    $b = sgPrepare($u, $template);
    app(Workflow::class)->send($u, $a->id);
    app(Workflow::class)->send($u, $b->id);
    $openA = sgOpen($a);
    $sessionA = sgVerify($openA['session']);
    $openB = sgOpen($b);
    $sessionB = sgVerify($openB['session']);
    expect($sessionA->document_sha256)->toBe($sessionB->document_sha256);
    $before = ['challenges' => Challenge::count(), 'events' => EvidenceEvent::count(), 'mail' => count($GLOBALS['signature_mail'])];

    // Opening B replaces the shared cookie; A's old form and URLs must never operate on B.
    $this->withCookie('signature_access', $openB['credential']);
    $stale = ['signing_session_id' => $sessionA->id];
    foreach (['challenge' => [], 'verify' => ['code' => '123456'], 'decline' => ['reason' => 'Synthetic stale tab'],
        'accept' => ['values' => ['signature1' => 'Yael Shalev'], 'consent' => '1', 'document_sha256' => $sessionA->document_sha256]] as $action => $data) {
        $this->post('/sign/'.$action, [...$data, ...$stale])->assertConflict();
        $this->post('/sign/'.$action, $data)->assertConflict();
    }
    foreach (['/sign', '/sign/document', '/sign/pages/1'] as $url) {
        $this->get($url.'?signing_session_id='.$sessionA->id)->assertConflict();
    }
    $this->get('/sign/document')->assertConflict();
    $this->get('/sign/pages/1')->assertConflict();
    expect(Challenge::count())->toBe($before['challenges'])
        ->and(EvidenceEvent::count())->toBe($before['events'])->and(count($GLOBALS['signature_mail']))->toBe($before['mail'])
        ->and(Acceptance::count())->toBe(0)->and($a->fresh()->status)->toBe('sent')->and($b->fresh()->status)->toBe('sent');

    $this->get('/sign')->assertRedirect('/sign?signing_session_id='.$sessionB->id);
    $this->get('/sign?signing_session_id='.$sessionB->id)->assertOk()->assertSee($sessionB->id);
    $document = $this->get('/sign/document?signing_session_id='.$sessionB->id)->assertOk()->getContent();
    expect(hash('sha256', $document))->toBe($sessionB->document_sha256);
    $accepted = ['signing_session_id' => $sessionB->id, 'values' => ['signature1' => 'Yael Shalev'], 'consent' => '1', 'document_sha256' => $sessionB->document_sha256];
    $this->post('/sign/accept', $accepted)->assertOk();
    $this->post('/sign/accept', $accepted)->assertOk(); // Same-session retries still return the one receipt.
    expect(Acceptance::where('request_id', $b->id)->count())->toBe(1)
        ->and(Acceptance::where('request_id', $a->id)->count())->toBe(0)->and($a->fresh()->status)->toBe('sent');
});
