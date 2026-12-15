<?php

namespace Awove\Signatures\Services;

use Awove\Core\Modules;
use Awove\Signatures\Access;
use Awove\Signatures\Contracts\SmsGateway;
use Awove\Signatures\Jobs\SendDelivery;
use Awove\Signatures\Models\Challenge;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

final class Deliveries
{
    private const LEASE_SECONDS = 120;

    public function queue(SignatureRequest $r, Recipient $p, string $kind, string $unique, array $payload = [], #[\SensitiveParameter] array $secrets = [], ?int $actorId = null): Delivery
    {
        abort_unless($p->request_id === $r->id && in_array($kind, ['invitation', 'reminder', 'verification', 'copy'], true), 403);
        unset($payload['actor_id'], $payload['authorization_ability'], $payload['origin_delivery_id'], $payload['first_attempt_at']);
        if ($kind === 'verification') {
            $challenge = Challenge::whereKey($payload['challenge_id'] ?? '')->where('request_id', $r->id)->where('recipient_id', $p->id)->firstOrFail();
            $payload = [...$payload, ...$this->authorityForSession($challenge->session)];
        } else {
            abort_if($kind === 'reminder' && $actorId === null, 403);
            $senderId = $r->frozen_config['sender']['id'] ?? $r->created_by;
            $payload = [...$payload, 'actor_id' => in_array($kind, ['reminder', 'copy'], true) ? ($actorId ?? $senderId) : $senderId,
                'authorization_ability' => $kind === 'reminder' ? 'remind' : 'send'];
        }
        $delivery = Delivery::firstOrCreate(['idempotency_key' => hash('sha256', 'signature-'.$r->id.'-'.$p->id.'-'.$kind.'-'.$unique)],
            ['request_id' => $r->id, 'recipient_id' => $p->id, 'kind' => $kind, 'status' => 'pending', 'payload' => $payload, 'secret_payload' => $secrets]);
        if ($delivery->wasRecentlyCreated) {
            SendDelivery::dispatch($delivery->id)->afterCommit();
        }

        return $delivery;
    }

    /** The originating invitation row, never recipient input, defines OTP delivery authority. */
    public function authorityForSession(SigningSession $session): array
    {
        abort_unless($session->invitation_id !== null, 403);
        $origin = Delivery::where('invitation_id', $session->invitation_id)->where('request_id', $session->request_id)
            ->where('recipient_id', $session->recipient_id)->whereIn('kind', ['invitation', 'reminder', 'copy'])->firstOrFail();
        $ability = $origin->kind === 'reminder' ? 'remind' : 'send';
        abort_unless(is_int($origin->payload['actor_id'] ?? null) && $origin->payload['actor_id'] > 0
            && ($origin->payload['authorization_ability'] ?? null) === $ability
            && (($session->purpose === 'copy') === ($origin->kind === 'copy')), 403);

        return ['actor_id' => $origin->payload['actor_id'], 'authorization_ability' => $ability, 'origin_delivery_id' => $origin->id];
    }

    public function deliver(string $id): void
    {
        if (! app(Modules::class)->enabled('signatures')) {
            return;
        }
        $meta = Delivery::findOrFail($id);
        $lease = $this->claim($meta);
        if ($lease === null) {
            return;
        }
        // The attempt marker and its credential are already durable. Keep the request lock
        // across the provider call so cancellation, rotation and another worker cannot race it.
        DB::transaction(function () use ($meta, $lease) {
            $r = SignatureRequest::whereKey($meta->request_id)->lockForUpdate()->firstOrFail();
            $d = Delivery::whereKey($meta->id)->lockForUpdate()->firstOrFail();
            if ($d->status !== 'sending' || ! is_string($d->lease_token) || ! hash_equals($d->lease_token, $lease)
                || $d->lease_expires_at === null || $d->lease_expires_at->isPast()) {
                return;
            }
            $p = Recipient::whereKey($d->recipient_id)->lockForUpdate()->firstOrFail();
            if (! $this->current($r, $p, $d) || ! $this->credentialCurrent($d)) {
                $this->suppress($d);

                return;
            }
            if ($this->outsideRetryWindow($d)) {
                $this->reconcile($r, $d);

                return;
            }
            try {
                $secrets = $d->secret_payload ?? [];
                if ($d->kind === 'verification') {
                    $challenge = Challenge::findOrFail($d->payload['challenge_id']);
                    if ($p->verification_method === 'sms') {
                        $providerId = app(SmsGateway::class)->sendCode($p->phone, $secrets['code'], $r->language, $d->idempotency_key);
                        $outcome = ['provider' => 'sms', 'id' => $providerId];
                    } else {
                        $outcome = $this->mail($r, $p, $d, $secrets['code'], null);
                    }
                    $challenge->update(['last_sent_at' => now()]);
                } else {
                    $invitation = Invitation::findOrFail($d->invitation_id);
                    $url = rtrim(config('app.url'), '/').'/sign/invitation/'.$invitation->id.'#'.$secrets['token'];
                    $outcome = $this->mail($r, $p, $d, null, $url);
                }
                $d->update(['status' => 'accepted', 'provider' => $outcome['provider'], 'provider_message_id' => $outcome['id'], 'accepted_at' => now(),
                    'secret_payload' => [], 'last_error_code' => null, 'lease_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => null]);
                app(Evidence::class)->append($r, 'delivery_accepted', ['delivery_id' => $d->id, 'kind' => $d->kind, 'provider' => $outcome['provider']], $p->id);
            } catch (\Throwable) {
                // Database/worker interruption can roll this whole transaction back. The separate
                // committed claim still records ambiguity, and maintenance recovers its expired lease.
                $d->update(['status' => $d->attempts >= 3 ? 'failed' : 'retry', 'failed_at' => now(), 'last_error_code' => 'DELIVERY_PROVIDER_FAILED',
                    'next_attempt_at' => now()->addMinutes(2), 'lease_token' => null, 'lease_expires_at' => null]);
                if ($d->attempts >= 3) {
                    $d->update(['secret_payload' => []]);
                }
                app(Evidence::class)->append($r, 'delivery_failed', ['delivery_id' => $d->id, 'kind' => $d->kind], $p->id, result: 'failed');
            }
        });
    }

    /** Claim once, and commit before any external side effect. Never rotate an existing credential. */
    private function claim(Delivery $meta): ?string
    {
        return DB::transaction(function () use ($meta) {
            $r = SignatureRequest::whereKey($meta->request_id)->lockForUpdate()->firstOrFail();
            $d = Delivery::whereKey($meta->id)->lockForUpdate()->firstOrFail();
            $recovering = $d->status === 'sending';
            if ($recovering) {
                if ($d->lease_expires_at !== null && $d->lease_expires_at->isFuture()) {
                    return null;
                }
            } elseif (! in_array($d->status, ['pending', 'retry']) || ($d->next_attempt_at && $d->next_attempt_at->isFuture())) {
                return null;
            }
            $p = Recipient::whereKey($d->recipient_id)->lockForUpdate()->firstOrFail();
            if (! $this->current($r, $p, $d)) {
                $this->suppress($d);

                return null;
            }
            if (($d->attempts > 0 || $recovering) && ($this->outsideRetryWindow($d) || $d->attempts >= 3)) {
                $this->reconcile($r, $d);

                return null;
            }
            if ($d->kind !== 'verification' && $d->invitation_id === null) {
                $token = app(GuestAccess::class)->token();
                $invitation = Invitation::create(['request_id' => $r->id, 'recipient_id' => $p->id, 'purpose' => $d->kind === 'copy' ? 'copy' : 'signing',
                    'token_hash' => hash('sha256', $token), 'expires_at' => $d->kind === 'copy' ? now()->addDays(config('signatures.copy_days', 30)) : $r->expires_at]);
                $d->invitation_id = $invitation->id;
                $d->secret_payload = ['token' => $token];
            }
            if (! $this->credentialCurrent($d)) {
                $this->suppress($d);

                return null;
            }
            $payload = $d->payload ?? [];
            // Legacy attempted rows use queue creation time conservatively; a fresh first dispatch
            // starts its own window, even if it waited in the queue for several days.
            $payload['first_attempt_at'] = $d->attempts === 0 && ! $recovering
                ? now()->utc()->toIso8601String() : $this->firstAttempt($d)->utc()->toIso8601String();
            $lease = bin2hex(random_bytes(32));
            $d->fill(['status' => 'sending', 'attempts' => $d->attempts + 1, 'payload' => $payload, 'lease_token' => $lease,
                'lease_expires_at' => now()->addSeconds(self::LEASE_SECONDS), 'next_attempt_at' => null])->save();

            return $lease;
        });
    }

    private function credentialCurrent(Delivery $d): bool
    {
        $secrets = $d->secret_payload ?? [];
        if ($d->kind === 'verification') {
            $challenge = Challenge::whereKey($d->payload['challenge_id'] ?? '')->where('request_id', $d->request_id)->where('recipient_id', $d->recipient_id)->first();

            return $challenge && ! $challenge->revoked_at && ! $challenge->consumed_at && $challenge->expires_at->isFuture() && ! empty($secrets['code']);
        }
        $invitation = Invitation::whereKey($d->invitation_id)->where('request_id', $d->request_id)->where('recipient_id', $d->recipient_id)->first();

        return $invitation && ! $invitation->revoked_at && ! $invitation->exchanged_at && $invitation->expires_at->isFuture() && ! empty($secrets['token']);
    }

    private function firstAttempt(Delivery $d): ?CarbonImmutable
    {
        if (! array_key_exists('first_attempt_at', $d->payload ?? [])) {
            return $d->created_at?->toImmutable();
        }
        $value = $d->payload['first_attempt_at'];
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $time = CarbonImmutable::parse($value);

            return $time->isFuture() ? null : $time;
        } catch (\Throwable) {
            return null;
        }
    }

    private function outsideRetryWindow(Delivery $d): bool
    {
        $first = $this->firstAttempt($d);

        return $first === null || $first->lte(now()->subHours(23));
    }

    private function suppress(Delivery $d): void
    {
        $d->update(['status' => 'suppressed', 'secret_payload' => [], 'lease_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => null]);
    }

    private function reconcile(SignatureRequest $r, Delivery $d): void
    {
        $d->update(['status' => 'failed', 'failed_at' => now(), 'last_error_code' => 'DELIVERY_RECONCILIATION_REQUIRED',
            'secret_payload' => [], 'lease_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => null]);
        app(Evidence::class)->append($r, 'delivery_failed', ['delivery_id' => $d->id, 'kind' => $d->kind, 'code' => 'DELIVERY_RECONCILIATION_REQUIRED'], $d->recipient_id, result: 'failed');
    }

    private function current(SignatureRequest $r, Recipient $p, Delivery $d): bool
    {
        if (! app(Modules::class)->enabled('signatures')) {
            return false;
        }
        try {
            $actorId = $d->payload['actor_id'] ?? null;
            $ability = $d->payload['authorization_ability'] ?? null;
            if (! is_int($actorId) || ! in_array($ability, ['send', 'remind'], true)) {
                return false;
            }
            if ($d->kind === 'verification') {
                $challenge = Challenge::whereKey($d->payload['challenge_id'] ?? '')->where('request_id', $r->id)->where('recipient_id', $p->id)->firstOrFail();
                $authority = $this->authorityForSession($challenge->session);
                if ($authority !== ['actor_id' => $actorId, 'authorization_ability' => $ability, 'origin_delivery_id' => $d->payload['origin_delivery_id'] ?? null]) {
                    return false;
                }
            } elseif ($ability !== ($d->kind === 'reminder' ? 'remind' : 'send')) {
                return false;
            }
            $actor = config('auth.providers.users.model')::find($actorId);
            Access::authorize($actor, $ability, $r);
            if ($d->kind === 'copy' || ($d->kind === 'verification' && $r->status === 'completed')) {
                Access::authorize($actor, 'documents.view', $r);
            }
        } catch (\Throwable) {
            return false;
        }
        if ($d->kind === 'copy') {
            return $r->status === 'completed' && $p->status === 'signed';
        }
        if (! in_array($r->status, Workflow::ACTIVE) || $r->expires_at->isPast()) {
            // A completed-copy OTP is valid after signing authority has ended.
            return $d->kind === 'verification' && $r->status === 'completed'
                && Challenge::whereKey($d->payload['challenge_id'] ?? '')->whereHas('session', fn ($q) => $q->where('purpose', 'copy')->whereNull('revoked_at'))->exists();
        }

        return in_array($p->status, ['invited', 'verified']);
    }

    private function mail(SignatureRequest $r, Recipient $p, Delivery $d, #[\SensitiveParameter] ?string $code, #[\SensitiveParameter] ?string $url): array
    {
        $label = fn (string $text, array $replace = []) => Lang::get($text, $replace, $r->language);
        $subject = $label($d->kind === 'verification' ? 'Your signing verification code' : ($d->kind === 'copy' ? 'Your completed agreement' : 'Invitation to sign a document'));
        $html = view('signatures::mail', ['language' => $r->language, 'business' => $r->frozen_config['sender']['business'], 'name' => $p->name,
            'subject' => $subject, 'code' => $code, 'url' => $url, 'label' => $label, 'kind' => $d->kind])->render();

        return app(MailGateway::class)->send($p->email, $subject, $html, $d->idempotency_key);
    }
}
