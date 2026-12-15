<?php

namespace Awove\Signatures\Services;

use Awove\Core\Modules;
use Awove\Signatures\Contracts\SmsGateway;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\Challenge;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GuestAccess
{
    public function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function exchange(string $id, #[\SensitiveParameter] string $token): array
    {
        abort_unless(app(Modules::class)->enabled('signatures') && preg_match('/^[a-f0-9]{64}$/D', $token), 403, __('This invitation is unavailable.'));
        $invitation = Invitation::findOrFail($id);

        return DB::transaction(function () use ($invitation, $token) {
            $r = SignatureRequest::whereKey($invitation->request_id)->lockForUpdate()->firstOrFail();
            $invite = Invitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            abort_unless($invite->expires_at->isFuture() && ! $invite->revoked_at && ! $invite->exchanged_at && hash_equals($invite->token_hash, hash('sha256', $token)), 403, __('This invitation is unavailable.'));
            if ($invite->purpose === 'copy') {
                abort_unless($r->status === 'completed', 409);
                $artifact = Artifact::where('request_id', $r->id)->where('kind', 'final')->firstOrFail();
            } else {
                abort_unless(in_array($r->status, Workflow::ACTIVE) && $r->expires_at->isFuture(), 409, __('This request is no longer available for signing.'));
                $artifact = Artifact::findOrFail($r->current_artifact_id);
            }
            $recipient = Recipient::whereKey($invite->recipient_id)->lockForUpdate()->firstOrFail();
            if ($invite->purpose === 'signing') {
                $this->turn($r, $recipient);
            }
            $invite->update(['exchanged_at' => now()]);
            SigningSession::where('recipient_id', $recipient->id)->where('purpose', $invite->purpose)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $secret = $this->token();
            $session = SigningSession::create(['request_id' => $r->id, 'recipient_id' => $recipient->id, 'invitation_id' => $invite->id,
                'purpose' => $invite->purpose, 'token_hash' => hash('sha256', $secret), 'document_sha256' => $artifact->sha256,
                'request_version' => $r->version, 'expires_at' => now()->addMinutes(config('signatures.session_minutes', 20)), 'verification_method' => $recipient->verification_method]);
            app(Evidence::class)->append($r, 'invitation_accessed', ['invitation_id' => $invite->id, 'purpose' => $invite->purpose], $recipient->id);

            return ['session' => $session, 'credential' => $session->id.'.'.$secret];
        });
    }

    public function resolve(#[\SensitiveParameter] ?string $credential, bool $verified = false): SigningSession
    {
        abort_unless(is_string($credential) && preg_match('/^([a-f0-9-]{36})\.([a-f0-9]{64})$/D', $credential, $parts), 403, __('Open your invitation to continue.'));
        $session = SigningSession::findOrFail($parts[1]);
        abort_unless(hash_equals($session->token_hash, hash('sha256', $parts[2])), 403);
        $this->valid($session, $verified);

        return $session;
    }

    public function valid(SigningSession $session, bool $verified = false): void
    {
        abort_unless(app(Modules::class)->enabled('signatures'), 404);
        $session = $session->fresh();
        abort_unless($session && ! $session->revoked_at && $session->expires_at->isFuture(), 403, __('Your signing session expired. Request a new invitation.'));
        $r = SignatureRequest::findOrFail($session->request_id);
        $recipient = Recipient::findOrFail($session->recipient_id);
        abort_unless($recipient->request_id === $r->id, 403);
        if ($session->purpose === 'copy') {
            abort_unless($r->status === 'completed', 403);
        } else {
            abort_unless(in_array($r->status, Workflow::ACTIVE) && $r->expires_at->isFuture(), 403, __('This request is no longer available for signing.'));
            $this->turn($r, $recipient);
            abort_unless(hash_equals($session->document_sha256, Artifact::findOrFail($r->current_artifact_id)->sha256), 409, __('The document revision changed.'));
        }
        if ($verified) {
            abort_unless($session->verified_at && $session->verification_method === $recipient->verification_method, 403, __('Verify your invitation first.'));
        }
    }

    private function turn(SignatureRequest $r, Recipient $recipient): void
    {
        abort_unless(in_array($recipient->status, ['invited', 'verified']) && ! Recipient::where('request_id', $r->id)->where('signing_order', '<', $recipient->signing_order)->where('status', '<>', 'signed')->exists(), 409, __('It is not this recipient’s turn.'));
    }

    public function challenge(SigningSession $session): Challenge
    {
        return DB::transaction(function () use ($session) {
            $r = SignatureRequest::whereKey($session->request_id)->lockForUpdate()->firstOrFail();
            $session = SigningSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->valid($session);
            abort_if($session->verified_at !== null, 409);
            $recipient = Recipient::findOrFail($session->recipient_id);
            $last = Challenge::where('recipient_id', $recipient->id)->latest('created_at')->first();
            abort_if($last && $last->created_at->gt(now()->subSeconds(config('signatures.otp_resend_seconds', 60))), 429, __('Please wait before resending.'));
            abort_if(Challenge::where('recipient_id', $recipient->id)->where('created_at', '>', now()->subHour())->count() >= 5, 429);
            if ($recipient->verification_method === 'sms') {
                abort_unless(app(SmsGateway::class)->configured(), 503, __('The required SMS provider is not configured. Email is not a fallback.'));
            }
            Challenge::where('session_id', $session->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $code = (string) random_int(100000, 999999);
            $destination = $recipient->verification_method === 'sms' ? $recipient->phone : $recipient->email;
            $challenge = Challenge::create(['request_id' => $r->id, 'recipient_id' => $recipient->id, 'session_id' => $session->id,
                'method' => $recipient->verification_method, 'destination_hash' => $this->hmac($destination),
                'code_hmac' => $this->hmac($session->id.':'.$code), 'binding_hash' => $this->hmac($session->id.':'.$r->id.':'.$session->document_sha256),
                'attempts' => 0, 'max_attempts' => config('signatures.otp_attempts', 5), 'expires_at' => now()->addMinutes(config('signatures.otp_minutes', 5))]);
            $authority = app(Deliveries::class)->authorityForSession($session);
            app(Deliveries::class)->queue($r, $recipient, 'verification', $challenge->id, ['challenge_id' => $challenge->id, ...$authority], ['code' => $code]);
            app(Evidence::class)->append($r, 'verification_requested', ['method' => $recipient->verification_method, 'challenge_id' => $challenge->id], $recipient->id);

            return $challenge;
        });
    }

    public function verify(SigningSession $session, #[\SensitiveParameter] string $code): void
    {
        $ok = DB::transaction(function () use ($session, $code) {
            $r = SignatureRequest::whereKey($session->request_id)->lockForUpdate()->firstOrFail();
            $session = SigningSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->valid($session);
            $challenge = Challenge::where('session_id', $session->id)->whereNull('revoked_at')->latest('created_at')->lockForUpdate()->first();
            if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast() || $challenge->attempts >= $challenge->max_attempts) {
                return false;
            }
            $challenge->increment('attempts');
            $valid = preg_match('/^[0-9]{6}$/D', $code) && hash_equals($challenge->code_hmac, $this->hmac($session->id.':'.$code))
                && hash_equals($challenge->binding_hash, $this->hmac($session->id.':'.$r->id.':'.$session->document_sha256));
            if (! $valid) {
                app(Evidence::class)->append($r, 'verification_failed', ['challenge_id' => $challenge->id], $session->recipient_id, result: 'denied');

                return false;
            }
            $challenge->update(['consumed_at' => now()]);
            $session->update(['verified_at' => now()]);
            if ($session->purpose === 'signing') {
                Recipient::whereKey($session->recipient_id)->update(['status' => 'verified', 'verified_at' => now()]);
            }
            app(Evidence::class)->append($r, 'verified', ['challenge_id' => $challenge->id, 'method' => $challenge->method], $session->recipient_id);

            return true;
        });
        // A failed attempt must COMMIT its counter before returning an error.
        if (! $ok) {
            throw ValidationException::withMessages(['code' => __('The code is incorrect, used or expired.')]);
        }
    }

    private function hmac(string $value): string
    {
        return hash_hmac('sha256', 'base-signatures:'.$value, (string) config('app.key'));
    }

    public function masked(Recipient $recipient): string
    {
        if ($recipient->verification_method === 'sms') {
            return '••••'.substr($recipient->phone, -4);
        }
        [$local, $domain] = explode('@', $recipient->email, 2);

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }
}
