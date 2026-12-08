<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Contact;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Finalization;
use Awove\Signatures\Services\Integrity;
use Awove\Signatures\Services\MailGateway;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Workflow;
use Awove\Signatures\SignaturesModule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-08T10:00:00Z'));
    $manifest = Installation::manifest();
    $manifest['modules'] = ['signatures'];
    $manifest['capabilities'] = ['sales' => true];
    $path = tempnam(sys_get_temp_dir(), 'signature-maintenance-manifest-');
    file_put_contents($path, json_encode($manifest));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
    Queue::fake();
    $directory = sys_get_temp_dir().'/signature-maintenance-key-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    file_put_contents($directory.'/key.json', json_encode(['schema' => 1, 'key_id' => 'synthetic-maintenance', 'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)), 'public_key' => base64_encode($public)]));
    chmod($directory.'/key.json', 0600);
    config(['signatures.seal_key_path' => $directory.'/key.json', 'signatures.seal_public_fingerprint' => hash('sha256', $public)]);
    $GLOBALS['signature_maintenance_directory'] = $directory;
    $GLOBALS['signature_maintenance_renders'] = [];
    $GLOBALS['signature_maintenance_failures'] = [];
    $GLOBALS['signature_maintenance_before_render'] = null;
    $this->maintenanceScopes = SignatureRequest::getAllGlobalScopes();
    // Force one valid stable ordering even before the fix; heap updates must not accidentally hide starvation.
    SignatureRequest::addGlobalScope('synthetic-stable-maintenance-order', fn ($query) => $query->orderBy('signature_requests.id'));
    $pdf = Mockery::mock(Pdf::class);
    $pdf->shouldReceive('ready')->andReturn(true);
    $pdf->shouldReceive('preflight')->andReturn(['ready' => true, 'renderer' => 'synthetic-maintenance-only']);
    $pdf->shouldReceive('render')->andReturnUsing(function ($bytes, $fields, $values) {
        preg_match('/% request: ([a-f0-9-]{36})/', $bytes, $match);
        $id = $match[1] ?? 'template';
        $GLOBALS['signature_maintenance_renders'][$id] = 1 + ($GLOBALS['signature_maintenance_renders'][$id] ?? 0);
        if ($callback = $GLOBALS['signature_maintenance_before_render']) {
            $GLOBALS['signature_maintenance_before_render'] = null;
            $callback();
        }
        if (in_array($id, $GLOBALS['signature_maintenance_failures'], true)) {
            throw new RuntimeException('Synthetic renderer failure, no provider involved.');
        }

        return $bytes."\n% synthetic values ".json_encode($values);
    });
    app()->instance(Pdf::class, $pdf);
    $mail = Mockery::mock(MailGateway::class);
    $mail->shouldReceive('configured')->andReturn(true);
    $mail->shouldNotReceive('send');
    app()->instance(MailGateway::class, $mail);
});

afterEach(function () {
    SignatureRequest::setAllGlobalScopes($this->maintenanceScopes);
    @unlink(config('core.manifest'));
    @unlink($GLOBALS['signature_maintenance_directory'].'/key.json');
    @rmdir($GLOBALS['signature_maintenance_directory']);
    unset($GLOBALS['signature_maintenance_directory'], $GLOBALS['signature_maintenance_renders'], $GLOBALS['signature_maintenance_failures'], $GLOBALS['signature_maintenance_before_render']);
});

function smOwner(): User
{
    $user = User::factory()->create(['name' => 'Noa Cohen', 'email' => 'noa.maintenance@example.test']);
    $user->assignRole('Employee');
    $user->givePermissionTo((new SignaturesModule)->permissions());

    return $user;
}

function smTemplate(User $user, int $people = 2): TemplateVersion
{
    $template = Template::create(['name' => 'Synthetic maintenance agreement', 'language' => 'en', 'created_by' => $user->id]);
    $source = app(Artifacts::class)->put(file_get_contents(base_path('tests/Fixtures/signatures/demo.pdf')), 'template', templateId: $template->id);
    $fields = [['key' => 'confidential_fee', 'label' => 'Fictional fee', 'type' => 'text', 'source' => 'sender', 'role' => null, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .1, 'width' => .6, 'height' => .05, 'font_size' => 12]];
    $roles = [];
    for ($order = 1; $order <= $people; $order++) {
        $roles[] = ['key' => 'signer'.$order, 'label' => 'Named signer', 'order' => $order];
        $fields[] = ['key' => 'signature'.$order, 'label' => 'Signature', 'type' => 'signature', 'source' => 'recipient', 'role' => 'signer'.$order, 'required' => true, 'page' => 1, 'x' => .1, 'y' => .2 + $order * .15, 'width' => .6, 'height' => .08, 'font_size' => 12];
    }
    $version = TemplateVersion::create(['template_id' => $template->id, 'version' => 1, 'artifact_id' => $source->id, 'fields' => $fields, 'roles' => $roles, 'policy' => ['method' => 'email', 'reminders' => true], 'consent_text' => 'Synthetic maintenance test only', 'consent_version' => 'synthetic-1', 'document_type' => 'demo', 'language' => 'en', 'retention_years' => 1, 'readiness' => ['pages' => [['page' => 1, 'width' => 595, 'height' => 842, 'rotation' => 0]]], 'created_by' => $user->id]);
    $template->update(['version' => 1, 'current_version_id' => $version->id]);

    return $version;
}

function smRequest(User $user, TemplateVersion $template, int $number, bool $due = false, ?CarbonImmutable $expires = null): SignatureRequest
{
    $id = '00000000-0000-7000-8000-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT);
    $contact = Contact::create(['name' => 'Yael Shalev', 'email' => 'yael.maintenance.'.$number.'@example.test', 'created_by' => $user->id, 'search_key' => 'yaelshalev']);
    $request = SignatureRequest::create(['id' => $id, 'template_version_id' => $template->id, 'contact_id' => $contact->id, 'created_by' => $user->id, 'title' => 'Synthetic agreement', 'language' => 'en', 'status' => 'draft', 'expires_at' => $expires ?? now()->toImmutable()->addDays(20), 'source_sha256' => $template->artifact->sha256, 'frozen_values' => ['confidential_fee' => 'SYNTHETIC-FEE-1500'],
        'frozen_config' => ['fields' => $template->fields, 'roles' => $template->roles, 'policy' => $template->policy, 'consent_text' => $template->consent_text, 'consent_version' => $template->consent_version, 'pages' => $template->readiness['pages'], 'retention_years' => 1, 'document_type' => 'demo', 'language' => 'en', 'timezone' => 'Asia/Jerusalem', 'sender' => ['id' => $user->id, 'name' => $user->name, 'business' => 'Fictional business'], 'renderer' => ['ready' => true, 'renderer' => 'synthetic-maintenance-only']]]);
    $bytes = app(Artifacts::class)->read($template->artifact)."\n% request: ".$id;
    $initial = app(Artifacts::class)->put($bytes, 'presented', $id, revision: 0);
    $request->update(['status' => 'sent', 'sent_at' => now()->subDays(4), 'initial_artifact_id' => $initial->id, 'current_artifact_id' => $initial->id]);
    foreach ($template->roles as $role) {
        $person = Recipient::create(['request_id' => $id, 'role' => $role['key'], 'name' => $role['order'] === 1 ? 'Yael Shalev' : 'Eitan Levi', 'email' => 'signer.'.$role['order'].'.'.$number.'@example.test', 'phone' => '+97250555010'.$role['order'], 'asserted_capacity' => 'Synthetic individual', 'signing_order' => $role['order'], 'verification_method' => 'email', 'status' => $role['order'] === 1 ? 'invited' : 'waiting']);
        if ($role['order'] === 1) {
            $sent = $due ? now()->subHours(49) : now()->subHour();
            Delivery::create(['request_id' => $id, 'recipient_id' => $person->id, 'kind' => 'invitation', 'status' => 'accepted', 'idempotency_key' => hash('sha256', $id.'-invitation'), 'payload' => ['actor_id' => $user->id, 'authorization_ability' => 'send'], 'created_at' => $sent, 'updated_at' => $sent, 'accepted_at' => $sent]);
        }
    }

    return $request->refresh();
}

function smAccept(SignatureRequest $request, int $order = 1): Acceptance
{
    $recipient = $request->recipients()->where('signing_order', $order)->firstOrFail();
    if ($recipient->status === 'waiting') {
        $recipient->update(['status' => 'invited']);
    }
    $recipient->update(['status' => 'verified', 'verified_at' => now()]);
    $artifact = $request->fresh()->currentArtifact;
    $session = SigningSession::create(['request_id' => $request->id, 'recipient_id' => $recipient->id, 'purpose' => 'signing', 'token_hash' => hash('sha256', $recipient->id), 'request_version' => $request->fresh()->version, 'document_sha256' => $artifact->sha256, 'expires_at' => now()->addHour(), 'verified_at' => now(), 'verification_method' => 'email']);
    $fields = ['signature'.$order => $recipient->name];
    $receipt = ['schema' => 'base-signatures-acceptance-1', 'request_id' => $request->id, 'recipient_id' => $recipient->id, 'document_sha256' => $artifact->sha256, 'fields' => $fields, 'verification_key' => app(Integrity::class)->publicIdentity()];
    $seal = app(Integrity::class)->seal($receipt);
    $acceptance = Acceptance::create(['request_id' => $request->id, 'recipient_id' => $recipient->id, 'artifact_id' => $artifact->id, 'session_id' => $session->id, 'document_sha256' => $artifact->sha256, 'fields' => $fields, 'consent_text' => 'Synthetic maintenance test only', 'consent_version' => 'synthetic-1', 'verification_method' => 'email', 'accepted_at' => now(), 'receipt' => $receipt, 'seal' => $seal['seal'], 'key_id' => $seal['key_id']]);
    $recipient->update(['status' => 'signed', 'signed_at' => now()]);
    $request->update(['status' => $request->recipients()->where('status', '<>', 'signed')->exists() ? 'in_progress' : 'finalizing']);

    return $acceptance;
}

function smWaiting(SignatureRequest $request): void
{
    smAccept($request);
    $revision = app(Artifacts::class)->put(app(Artifacts::class)->read($request->fresh()->initialArtifact).' SYNTHETIC-ADVANCED', 'presented', $request->id, revision: 1);
    $request->update(['revision' => 1, 'current_artifact_id' => $revision->id]);
    $request->recipients()->where('signing_order', 2)->firstOrFail()->update(['status' => 'invited']);
}

function smSnapshot(): string
{
    $tables = ['signature_requests', 'signature_recipients', 'signature_deliveries', 'signature_artifacts', 'signature_acceptances', 'signature_evidence_events'];
    if (Schema::hasTable('signature_maintenance_cursors')) {
        $tables[] = 'signature_maintenance_cursors';
    }
    $rows = [];
    foreach ($tables as $table) {
        $rows[$table] = DB::table($table)->orderBy($table === 'signature_maintenance_cursors' ? 'lane' : 'id')->get()->all();
    }

    return hash('sha256', json_encode($rows));
}

it('reaches due reminders beyond a stable first fifty not-due requests with bounded batches', function () {
    $owner = smOwner();
    $template = smTemplate($owner);
    for ($number = 1; $number <= 105; $number++) {
        smRequest($owner, $template, $number, $number > 50);
    }
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(50);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(55);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(55);
});

it('advances recoverable finalizations beyond twenty-five already advanced requests without exceeding the batch', function () {
    $owner = smOwner();
    $template = smTemplate($owner);
    for ($number = 1; $number <= 25; $number++) {
        smWaiting(smRequest($owner, $template, $number));
    }
    $last = null;
    for ($number = 26; $number <= 55; $number++) {
        $last = smRequest($owner, $template, $number);
        smAccept($last);
        smAccept($last, 2);
    }
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(SignatureRequest::where('status', 'completed')->count())->toBe(25)
        ->and(SignatureRequest::where('status', 'in_progress')->count())->toBe(25);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(SignatureRequest::where('status', 'completed')->count())->toBe(30);
    $count = Artifact::count();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Artifact::count())->toBe($count)->and(Acceptance::count())->toBe(85);
});

it('backs off persistent failures while later finalizations progress and retains accepted evidence', function () {
    $owner = smOwner();
    $template = smTemplate($owner, 1);
    for ($number = 1; $number <= 27; $number++) {
        $request = smRequest($owner, $template, $number);
        smAccept($request);
    }
    $failed = SignatureRequest::orderBy('id')->firstOrFail();
    $GLOBALS['signature_maintenance_failures'] = [$failed->id];
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(SignatureRequest::where('status', 'completed')->count())->toBe(24)
        ->and($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(1)
        ->and($failed->fresh()->last_error_code)->toBe('FINALIZATION_RETRY_REQUIRED');
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(SignatureRequest::where('status', 'completed')->count())->toBe(26)
        ->and($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(1);
    $this->travel(14)->minutes();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(1);
    $this->travel(1)->minutes();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(2)
        ->and(Acceptance::count())->toBe(27)->and(EvidenceEvent::where('event', 'finalization_failed')->count())->toBe(1);
});

it('wraps durable reminder progression past denied actors and notices new lower IDs without duplicates', function () {
    $owner = smOwner();
    $blocked = User::factory()->create(['name' => 'Eitan Levi', 'email' => 'eitan.denied@example.test']);
    $blocked->assignRole('Employee');
    $blocked->givePermissionTo((new SignaturesModule)->permissions());
    $blocked->revokePermissionTo('signatures.remind');
    $template = smTemplate($owner);
    for ($number = 10; $number <= 59; $number++) {
        smRequest($blocked, $template, $number, true);
    }
    $due = smRequest($owner, $template, 60, true);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(0);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(1);
    $new = smRequest($owner, $template, 1, true);
    $this->artisan('signatures:maintain')->assertSuccessful();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(2)
        ->and(Delivery::where('kind', 'reminder')->where('request_id', $due->id)->count())->toBe(1)
        ->and(Delivery::where('kind', 'reminder')->where('request_id', $new->id)->count())->toBe(1);
    expect(DB::table('signature_maintenance_cursors')->where('lane', 'reminders')->value('last_request_id'))->not->toBeNull();
});

it('rechecks terminal state and expiry after claiming work and never duplicates completed artifacts', function () {
    $owner = smOwner();
    $template = smTemplate($owner);
    $requests = [];
    for ($number = 1; $number <= 5; $number++) {
        $requests[$number] = smRequest($owner, $template, $number, expires: $number === 5 ? now()->toImmutable()->addMinutes(30) : null);
        smAccept($requests[$number]);
    }
    smAccept($requests[1], 2);
    $GLOBALS['signature_maintenance_before_render'] = function () use ($requests, $owner) {
        smAccept($requests[2], 2);
        app(Finalization::class)->advance($requests[2]->id);
        app(Workflow::class)->stop($owner, $requests[3]->id, 'cancelled');
        $requests[4]->update(['status' => 'declined', 'declined_at' => now()]);
        $this->travel(31)->minutes();
    };
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($requests[1]->fresh()->status)->toBe('completed')
        ->and($requests[2]->fresh()->status)->toBe('completed')
        ->and($requests[3]->fresh()->status)->toBe('cancelled')
        ->and($requests[4]->fresh()->status)->toBe('declined')
        ->and($requests[5]->fresh()->revision)->toBe(0)
        ->and($GLOBALS['signature_maintenance_renders'][$requests[2]->id])->toBe(1);
    $count = Artifact::count();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($requests[5]->fresh()->status)->toBe('expired')->and(Artifact::count())->toBe($count);
});

it('keeps dry-run and disabled execution free of messages workflow changes and scheduling mutations', function () {
    $owner = smOwner();
    $template = smTemplate($owner);
    smRequest($owner, $template, 1, true);
    $pending = smRequest($owner, $template, 2);
    smAccept($pending);
    smRequest($owner, $template, 3, true, now()->toImmutable()->subMinute());
    DB::table('signature_maintenance_cursors')->insert([['lane' => 'processing', 'last_request_id' => $pending->id, 'cycle_started_at' => now()->subMinute()], ['lane' => 'reminders', 'last_request_id' => $pending->id, 'cycle_started_at' => now()->subMinute()]]);
    $before = smSnapshot();
    $this->artisan('signatures:maintain', ['--dry-run' => true])->assertSuccessful();
    expect(smSnapshot())->toBe($before);
    Queue::assertNothingPushed();
    $manifest = Installation::manifest();
    $manifest['modules'] = [];
    file_put_contents(config('core.manifest'), json_encode($manifest));
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(smSnapshot())->toBe($before)->and($GLOBALS['signature_maintenance_renders'])->toBe([]);
    Queue::assertNothingPushed();
});

it('finishes a finite reminder generation despite higher-ID arrivals and revisits earlier skipped work', function () {
    $owner = smOwner();
    $blocked = User::factory()->create(['name' => 'Eitan Levi', 'email' => 'eitan.cycle@example.test']);
    $blocked->assignRole('Employee');
    $blocked->givePermissionTo((new SignaturesModule)->permissions());
    $blocked->revokePermissionTo('signatures.remind');
    $template = smTemplate($owner);
    $earlier = smRequest($blocked, $template, 1, true);
    for ($number = 2; $number <= 101; $number++) {
        smRequest($owner, $template, $number, true);
    }
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(49);
    $cutoff = DB::table('signature_maintenance_cursors')->where('lane', 'reminders')->value('cycle_started_at');
    $blocked->givePermissionTo('signatures.remind');
    $this->travel(1)->seconds();
    for ($number = 102; $number <= 151; $number++) {
        smRequest($owner, $template, $number, true);
    }
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(99)
        ->and(DB::table('signature_maintenance_cursors')->where('lane', 'reminders')->value('cycle_started_at'))->toBe($cutoff)
        ->and(Delivery::where('kind', 'reminder')->where('request_id', $earlier->id)->count())->toBe(0);
    $this->travel(1)->seconds();
    for ($number = 152; $number <= 201; $number++) {
        smRequest($owner, $template, $number, true);
    }
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect(Delivery::where('kind', 'reminder')->count())->toBe(149)
        ->and(Delivery::where('kind', 'reminder')->where('request_id', $earlier->id)->count())->toBe(1)
        ->and(DB::table('signature_maintenance_cursors')->where('lane', 'reminders')->value('cycle_started_at'))->not->toBe($cutoff);
});

it('rechecks retry backoff when another worker fails a request after its maintenance batch was claimed', function () {
    $owner = smOwner();
    $template = smTemplate($owner, 1);
    $first = smRequest($owner, $template, 1);
    $failed = smRequest($owner, $template, 2);
    smAccept($first);
    smAccept($failed);
    $GLOBALS['signature_maintenance_failures'] = [$failed->id];
    // This is the valid interleaving of a queue worker finishing B while maintenance is rendering A.
    $GLOBALS['signature_maintenance_before_render'] = fn () => app(Finalization::class)->advance($failed->id);
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($first->fresh()->status)->toBe('completed')
        ->and($failed->fresh()->last_error_code)->toBe('FINALIZATION_RETRY_REQUIRED')
        ->and($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(1)
        ->and(Acceptance::count())->toBe(2);
    $artifacts = Artifact::count();
    $this->artisan('signatures:maintain')->assertSuccessful();
    expect($GLOBALS['signature_maintenance_renders'][$failed->id])->toBe(1)
        ->and(Artifact::count())->toBe($artifacts)->and(EvidenceEvent::where('event', 'finalization_failed')->count())->toBe(1);
});
