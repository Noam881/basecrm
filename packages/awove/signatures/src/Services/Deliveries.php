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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

final class Deliveries
{
    public function queue(SignatureRequest $r, Recipient $p, string $kind, string $unique, array $payload = [], #[\SensitiveParameter] array $secrets = [], ?int $actorId = null): Delivery
    {
        abort_unless($p->request_id === $r->id && in_array($kind, ['invitation', 'reminder', 'verification', 'copy'], true), 403);
        unset($payload['actor_id'], $payload['authorization_ability'], $payload['origin_delivery_id']);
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
        // Persist invitation/secret material BEFORE any external side effect. A rollback after
        // provider acceptance can then retry the identical payload with the same provider key.
        DB::transaction(function () use ($meta) {
            $r = SignatureRequest::whereKey($meta->request_id)->lockForUpdate()->firstOrFail();
            $d = Delivery::whereKey($meta->id)->lockForUpdate()->firstOrFail();
            if (! in_array($d->status, ['pending', 'retry']) || $d->kind === 'verification' || $d->invitation_id) {
                return;
            }
            $p = Recipient::whereKey($d->recipient_id)->lockForUpdate()->firstOrFail();
            if (! $this->current($r, $p, $d)) {
                return;
            }
            $token = app(GuestAccess::class)->token();
            $invitation = Invitation::create(['request_id' => $r->id, 'recipient_id' => $p->id, 'purpose' => $d->kind === 'copy' ? 'copy' : 'signing',
                'token_hash' => hash('sha256', $token), 'expires_at' => $d->kind === 'copy' ? now()->addDays(config('signatures.copy_days', 30)) : $r->expires_at]);
            $d->update(['invitation_id' => $invitation->id, 'secret_payload' => ['token' => $token]]);
        });
        // Request lock orders mail, signing, cancellation and reminders consistently.
        DB::transaction(function () use ($meta) {
            $r = SignatureRequest::whereKey($meta->request_id)->lockForUpdate()->firstOrFail();
            $d = Delivery::whereKey($meta->id)->lockForUpdate()->firstOrFail();
            if (! in_array($d->status, ['pending', 'retry']) || ($d->next_attempt_at && $d->next_attempt_at->isFuture())) {
                return;
            }
            $p = Recipient::whereKey($d->recipient_id)->lockForUpdate()->firstOrFail();
            if (! $this->current($r, $p, $d)) {
                $d->update(['status' => 'suppressed', 'secret_payload' => []]);

                return;
            }
            // Resend's idempotency window is 24h. Never blindly retry an ambiguous old send outside it.
            if ($d->attempts > 0 && $d->created_at->lt(now()->subHours(23))) {
                $d->update(['status' => 'failed', 'last_error_code' => 'DELIVERY_RECONCILIATION_REQUIRED', 'secret_payload' => []]);

                return;
            }
            $d->increment('attempts');
            $d->update(['status' => 'sending']);
            try {
                $secrets = $d->secret_payload ?? [];
                if ($d->kind === 'verification') {
                    $challenge = Challenge::findOrFail($d->payload['challenge_id']);
                    if ($challenge->revoked_at || $challenge->consumed_at || $challenge->expires_at->isPast() || empty($secrets['code'])) {
                        $d->update(['status' => 'suppressed', 'secret_payload' => []]);

                        return;
                    }
                    if ($p->verification_method === 'sms') {
                        $providerId = app(SmsGateway::class)->sendCode($p->phone, $secrets['code'], $r->language, $d->idempotency_key);
                        $outcome = ['provider' => 'sms', 'id' => $providerId];
                    } else {
                        $outcome = $this->mail($r, $p, $d, $secrets['code'], null);
                    }
                    $challenge->update(['last_sent_at' => now()]);
                } else {
                    $invitation = Invitation::findOrFail($d->invitation_id);
                    if ($invitation->revoked_at || $invitation->exchanged_at || empty($secrets['token'])) {
                        $d->update(['status' => 'suppressed', 'secret_payload' => []]);

                        return;
                    }
                    $url = rtrim(config('app.url'), '/').'/sign/invitation/'.$invitation->id.'#'.$secrets['token'];
                    $outcome = $this->mail($r, $p, $d, null, $url);
                }
                $d->update(['status' => 'accepted', 'provider' => $outcome['provider'], 'provider_message_id' => $outcome['id'], 'accepted_at' => now(), 'secret_payload' => [], 'last_error_code' => null]);
                app(Evidence::class)->append($r, 'delivery_accepted', ['delivery_id' => $d->id, 'kind' => $d->kind, 'provider' => $outcome['provider']], $p->id);
            } catch (\Throwable) {
                // Provider errors can contain bodies, destinations or credentials. Persist only this safe code.
                $d->update(['status' => $d->attempts >= 3 ? 'failed' : 'retry', 'failed_at' => now(), 'last_error_code' => 'DELIVERY_PROVIDER_FAILED', 'next_attempt_at' => now()->addMinutes(2)]);
                if ($d->attempts >= 3) {
                    $d->update(['secret_payload' => []]);
                }
                app(Evidence::class)->append($r, 'delivery_failed', ['delivery_id' => $d->id, 'kind' => $d->kind], $p->id, result: 'failed');
            }
        });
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
