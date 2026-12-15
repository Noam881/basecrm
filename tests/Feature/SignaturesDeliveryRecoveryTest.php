<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Contact;
use Awove\Signatures\Jobs\SendDelivery;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Deliveries;
use Awove\Signatures\Services\MailGateway;
use Awove\Signatures\Services\Workflow;
use Awove\Signatures\SignaturesModule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15T10:00:00Z'));
    $manifest = Installation::manifest();
    $manifest['modules'] = ['signatures'];
    $path = tempnam(sys_get_temp_dir(), 'signature-delivery-recovery-');
    file_put_contents($path, json_encode($manifest));
    config(['core.manifest' => $path]);
    $this->artisan('crm:install')->assertSuccessful();
    Storage::fake('local');
    Queue::fake();
    $GLOBALS['sdr_calls'] = [];
    $GLOBALS['sdr_ledger'] = [];
    $GLOBALS['sdr_abort_next_transaction'] = false;
    $GLOBALS['sdr_transport_hook'] = null;
    $mail = Mockery::mock(MailGateway::class);
    $mail->shouldReceive('configured')->andReturn(true);
    $mail->shouldReceive('send')->andReturnUsing(function ($to, $subject, $html, $key) {
        $GLOBALS['sdr_calls'][] = ['to' => $to, 'body_sha256' => hash('sha256', $html), 'key' => $key];
        $GLOBALS['sdr_ledger'][$key] ??= ['provider' => 'synthetic-memory', 'id' => 'synthetic-accepted-'.count($GLOBALS['sdr_ledger'])];
        if ($hook = $GLOBALS['sdr_transport_hook']) {
            $GLOBALS['sdr_transport_hook'] = null;
            $hook();
        }
        if ($GLOBALS['sdr_abort_next_transaction']) {
            $GLOBALS['sdr_abort_next_transaction'] = false;
            // External acceptance has occurred. A real PostgreSQL error now aborts only the
            // send transaction; its handler cannot turn this into a committed provider retry.
            DB::statement('SELECT 1 / 0');
        }

        return $GLOBALS['sdr_ledger'][$key];
    });
    app()->instance(MailGateway::class, $mail);
});

afterEach(function () {
    @unlink(config('core.manifest'));
    $this->travelBack();
    unset($GLOBALS['sdr_calls'], $GLOBALS['sdr_ledger'], $GLOBALS['sdr_abort_next_transaction'], $GLOBALS['sdr_transport_hook']);
});

function sdrFixture(string $kind = 'invitation'): array
{
    $actor = User::factory()->create(['name' => 'Noa Cohen', 'email' => 'noa.delivery-recovery@example.test']);
    $actor->assignRole('Employee');
    $actor->givePermissionTo((new SignaturesModule)->permissions());
    $contact = Contact::create(['name' => 'Yael Shalev', 'created_by' => $actor->id, 'search_key' => 'yaelshalev']);
    $template = Template::create(['name' => 'Synthetic delivery recovery agreement', 'language' => 'en', 'created_by' => $actor->id]);
    $bytes = file_get_contents(base_path('tests/Fixtures/signatures/demo.pdf'));
    $source = app(Artifacts::class)->put($bytes, 'template', templateId: $template->id);
    $version = TemplateVersion::create(['template_id' => $template->id, 'version' => 1, 'artifact_id' => $source->id, 'fields' => [],
        'roles' => [['key' => 'signer', 'label' => 'Signer', 'order' => 1]], 'policy' => ['method' => 'email', 'reminders' => true],
        'consent_text' => 'Synthetic only', 'consent_version' => 'delivery-recovery-1', 'document_type' => 'demo', 'language' => 'en',
        'retention_years' => 1, 'readiness' => ['pages' => []], 'created_by' => $actor->id]);
    $request = SignatureRequest::create(['template_version_id' => $version->id, 'contact_id' => $contact->id, 'created_by' => $actor->id,
        'title' => 'Synthetic recovery agreement', 'language' => 'en', 'status' => 'draft', 'expires_at' => now()->addDays(7),
        'source_sha256' => $source->sha256, 'frozen_values' => [], 'frozen_config' => ['policy' => $version->policy,
            'sender' => ['id' => $actor->id, 'name' => $actor->name, 'business' => 'Fictional office']]]);
    $presented = app(Artifacts::class)->put($bytes, 'presented', $request->id);
    $request->update(['status' => 'sent', 'sent_at' => now(), 'initial_artifact_id' => $presented->id, 'current_artifact_id' => $presented->id]);
    $recipient = Recipient::create(['request_id' => $request->id, 'role' => 'signer', 'name' => 'Yael Shalev', 'email' => 'yael.delivery-recovery@example.test',
        'signing_order' => 1, 'verification_method' => 'email', 'status' => 'invited']);
    if ($kind === 'copy') {
        $recipient->update(['status' => 'verified', 'verified_at' => now()]);
        $recipient->update(['status' => 'signed', 'signed_at' => now()]);
        $request->update(['status' => 'finalizing']);
        $request->update(['status' => 'completed', 'completed_at' => now()]);
    }
    $delivery = app(Deliveries::class)->queue($request, $recipient, $kind, 'synthetic-first', ['first_attempt_at' => '2000-01-01T00:00:00Z']);

    return compact('actor', 'request', 'recipient', 'delivery');
}

function sdrAbort(Delivery $delivery): Delivery
{
    $GLOBALS['sdr_abort_next_transaction'] = true;
    expect(fn () => app(Deliveries::class)->deliver($delivery->id))->toThrow(QueryException::class);

    return $delivery->fresh();
}

it('retains the first attempt after provider acceptance and transaction rollback then recovers through maintenance', function () {
    $f = sdrFixture();
    $delivery = sdrAbort($f['delivery']);
    expect($delivery->status)->toBe('sending')->and($delivery->attempts)->toBe(1)
        ->and($delivery->lease_token)->not->toBeNull()->and($delivery->lease_expires_at->isFuture())->toBeTrue()
        ->and($delivery->payload['first_attempt_at'])->toBe(now()->utc()->toIso8601String())
        ->and(count($GLOBALS['sdr_calls']))->toBe(1);
    $token = $delivery->secret_payload;
    $invite = $delivery->invitation_id;
    app(Deliveries::class)->deliver($delivery->id);
    expect(count($GLOBALS['sdr_calls']))->toBe(1);
    $this->travel(121)->seconds();
    Queue::fake();
    $this->artisan('signatures:maintain')->assertSuccessful();
    Queue::assertPushed(SendDelivery::class, fn ($job) => $job->deliveryId === $delivery->id);
    app(Deliveries::class)->deliver($delivery->id);
    $recovered = $delivery->fresh();
    expect($recovered->status)->toBe('accepted')->and($recovered->attempts)->toBe(2)
        ->and($recovered->invitation_id)->toBe($invite)->and($recovered->lease_token)->toBeNull()
        ->and($recovered->payload['first_attempt_at'])->toBe($delivery->payload['first_attempt_at'])
        ->and($recovered->secret_payload)->toBe([])->and($GLOBALS['sdr_calls'][1])->toBe($GLOBALS['sdr_calls'][0])
        ->and(count($GLOBALS['sdr_ledger']))->toBe(1)->and($token)->toHaveKey('token');
});

it('requires reconciliation instead of replaying an ambiguous old invitation or completed copy', function (string $kind) {
    $f = sdrFixture($kind);
    $delivery = sdrAbort($f['delivery']);
    $firstAttempt = $delivery->payload['first_attempt_at'] ?? null;
    $this->travel(25)->hours();
    Queue::fake();
    $this->artisan('signatures:maintain')->assertSuccessful();
    Queue::assertPushed(SendDelivery::class, fn ($job) => $job->deliveryId === $delivery->id);
    app(Deliveries::class)->deliver($delivery->id);
    expect($delivery->fresh()->status)->toBe('failed')
        ->and($delivery->fresh()->last_error_code)->toBe('DELIVERY_RECONCILIATION_REQUIRED')
        ->and($delivery->fresh()->secret_payload)->toBe([])->and($delivery->fresh()->lease_token)->toBeNull()
        ->and($delivery->fresh()->payload['first_attempt_at'])->toBe($firstAttempt)
        ->and(count($GLOBALS['sdr_calls']))->toBe(1);
})->with(['invitation', 'copy']);

it('anchors a fresh first attempt to actual dispatch rather than an old queue creation time', function () {
    $f = sdrFixture();
    expect($f['delivery']->payload)->not->toHaveKey('first_attempt_at');
    $f['delivery']->update(['created_at' => now()->subDays(3)]);
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect($f['delivery']->fresh()->status)->toBe('accepted')->and(count($GLOBALS['sdr_calls']))->toBe(1)
        ->and($f['delivery']->fresh()->payload['first_attempt_at'])->toBe(now()->utc()->toIso8601String());
});

it('does not send after permission state or module availability changes between durable claim and dispatch', function (string $change) {
    $f = sdrFixture();
    $armed = true;
    Event::listen(TransactionCommitted::class, function ($event) use (&$armed, $change, $f) {
        $delivery = $f['delivery']->fresh();
        if (! $armed || $delivery->status !== 'sending' || $event->connection->transactionLevel() !== 1) {
            return;
        }
        $armed = false;
        if ($change === 'permission') {
            $f['actor']->revokePermissionTo('signatures.send');
        } elseif ($change === 'cancelled') {
            app(Workflow::class)->stop($f['actor'], $f['request']->id, 'cancelled');
        } else {
            $manifest = Installation::manifest();
            $manifest['modules'] = [];
            file_put_contents(config('core.manifest'), json_encode($manifest));
        }
    });
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect($armed)->toBeFalse()->and(count($GLOBALS['sdr_calls']))->toBe(0)
        ->and($f['delivery']->fresh()->status)->toBe('suppressed')->and($f['delivery']->fresh()->secret_payload)->toBe([])
        ->and($f['delivery']->fresh()->lease_token)->toBeNull();
})->with(['permission', 'cancelled', 'disabled']);

it('does not dispatch another provider call when a duplicate worker enters an owned live lease', function () {
    $f = sdrFixture();
    $GLOBALS['sdr_transport_hook'] = fn () => app(Deliveries::class)->deliver($f['delivery']->id);
    app(Deliveries::class)->deliver($f['delivery']->id);
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect(count($GLOBALS['sdr_calls']))->toBe(1)->and($f['delivery']->fresh()->attempts)->toBe(1)
        ->and($f['delivery']->fresh()->status)->toBe('accepted');
});

it('retains the original window and stops after three interrupted provider attempts', function () {
    $f = sdrFixture();
    $first = now()->utc()->toIso8601String();
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $delivery = sdrAbort($f['delivery']);
        expect($delivery->attempts)->toBe($attempt)->and($delivery->payload['first_attempt_at'])->toBe($first);
        $this->travel(121)->seconds();
    }
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect(count($GLOBALS['sdr_calls']))->toBe(3)->and(count($GLOBALS['sdr_ledger']))->toBe(1)
        ->and($f['delivery']->fresh()->status)->toBe('failed')
        ->and($f['delivery']->fresh()->last_error_code)->toBe('DELIVERY_RECONCILIATION_REQUIRED')
        ->and($f['delivery']->fresh()->payload['first_attempt_at'])->toBe($first);
});

it('picks up a legacy sending row without a lease and reconciles its unknown old attempt', function () {
    $f = sdrFixture();
    $f['delivery']->update(['status' => 'sending', 'attempts' => 1, 'lease_token' => null, 'lease_expires_at' => null, 'created_at' => now()->subHours(25)]);
    Queue::fake();
    $this->artisan('signatures:maintain')->assertSuccessful();
    Queue::assertPushed(SendDelivery::class, fn ($job) => $job->deliveryId === $f['delivery']->id);
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect($f['delivery']->fresh()->status)->toBe('failed')
        ->and($f['delivery']->fresh()->last_error_code)->toBe('DELIVERY_RECONCILIATION_REQUIRED')
        ->and(count($GLOBALS['sdr_calls']))->toBe(0);
});

it('fails closed instead of extending an attempted delivery with an invalid first-attempt marker', function (string $marker) {
    $f = sdrFixture();
    $f['delivery']->update(['status' => 'sending', 'attempts' => 1, 'payload' => [...$f['delivery']->payload, 'first_attempt_at' => $marker], 'lease_expires_at' => now()->subMinute()]);
    app(Deliveries::class)->deliver($f['delivery']->id);
    expect($f['delivery']->fresh()->status)->toBe('failed')
        ->and($f['delivery']->fresh()->last_error_code)->toBe('DELIVERY_RECONCILIATION_REQUIRED')
        ->and(count($GLOBALS['sdr_calls']))->toBe(0);
})->with(['not-a-time', '2026-12-16T10:00:00Z']);

it('keeps maintenance recovery bounded when more than one hundred sending leases expire', function () {
    $f = sdrFixture();
    $f['delivery']->update(['status' => 'sending', 'attempts' => 1]);
    for ($number = 1; $number <= 100; $number++) {
        Delivery::create(['request_id' => $f['request']->id, 'recipient_id' => $f['recipient']->id, 'kind' => 'invitation',
            'status' => 'sending', 'attempts' => 1, 'payload' => $f['delivery']->payload,
            'idempotency_key' => hash('sha256', 'synthetic-recovery-'.$number)]);
    }
    Queue::fake();
    $this->artisan('signatures:maintain')->assertSuccessful();
    Queue::assertPushed(SendDelivery::class, 100);
    expect(Queue::pushed(SendDelivery::class)->map(fn ($job) => $job->deliveryId)->unique()->count())->toBe(100)
        ->and(Delivery::where('status', 'sending')->count())->toBe(101)->and(count($GLOBALS['sdr_calls']))->toBe(0);
});

it('clears ambiguous credentials when an authenticated provider callback repairs the interrupted send', function (string $status) {
    $f = sdrFixture();
    $delivery = sdrAbort($f['delivery']);
    $anchor = $delivery->payload['first_attempt_at'];
    $invitationHash = Invitation::findOrFail($delivery->invitation_id)->token_hash;
    $delivery->update(['next_attempt_at' => now()->addMinute()]);
    $secret = random_bytes(32);
    config(['signatures.resend_webhook_secret' => 'whsec_'.base64_encode($secret)]);
    $body = json_encode(['type' => 'email.'.$status, 'data' => ['email_id' => 'synthetic-repaired-message', 'tags' => ['base_signature_outbox' => $delivery->idempotency_key]]]);
    $id = 'synthetic-repaired-event';
    $timestamp = (string) time();
    $headers = ['Content-Type' => 'application/json', 'svix-id' => $id, 'svix-timestamp' => $timestamp,
        'svix-signature' => 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$body, $secret, true))];
    foreach ([1, 2] as $attempt) {
        $this->call('POST', '/signatures/webhooks/resend', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertNoContent();
    }
    app(Deliveries::class)->deliver($delivery->id);
    $repaired = $delivery->fresh();
    expect($repaired->status)->toBe($status)->and($repaired->secret_payload)->toBe([])
        ->and($repaired->lease_token)->toBeNull()->and($repaired->lease_expires_at)->toBeNull()->and($repaired->next_attempt_at)->toBeNull()
        ->and($repaired->payload['first_attempt_at'])->toBe($anchor)
        ->and(Invitation::findOrFail($delivery->invitation_id)->token_hash)->toBe($invitationHash)
        ->and(EvidenceEvent::where('event', 'delivery_'.$status)->count())->toBe(1)
        ->and(count($GLOBALS['sdr_calls']))->toBe(1);
})->with(['delivered', 'bounced', 'failed']);
