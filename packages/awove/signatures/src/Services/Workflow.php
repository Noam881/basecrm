<?php

namespace Awove\Signatures\Services;

use Awove\Core\Installation;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Models\Lead;
use Awove\Core\Modules;
use Awove\Signatures\Access;
use Awove\Signatures\Contracts\SmsGateway;
use Awove\Signatures\Events\RequestChanged;
use Awove\Signatures\Jobs\AdvanceRequest;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\Challenge;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\Invitation;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Models\TemplateVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class Workflow
{
    public const ACTIVE = ['sent', 'in_progress'];

    public const TERMINAL = ['completed', 'declined', 'expired', 'cancelled'];

    public function prepare($user, #[\SensitiveParameter] array $input): SignatureRequest
    {
        Access::authorize($user, 'prepare');
        $data = validator($input, [
            'draft_id' => 'nullable|uuid', 'version' => 'nullable|required_with:draft_id|integer|min:1',
            'explanation' => 'nullable|array', 'explanation.performed_at' => ['required_with:explanation', 'date', 'before_or_equal:now', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D'],
            'explanation.method' => 'required_with:explanation|in:in_person,phone,video,other',
            'explanation.language' => 'required_with:explanation|string|max:40', 'explanation.summary' => 'nullable|string|max:1000',
            'template_version_id' => 'required|integer', 'title' => 'nullable|string|max:160',
            'contact_id' => 'nullable|integer', 'company_id' => 'nullable|integer', 'lead_id' => 'nullable|integer',
            'expires_at' => 'nullable|date|after:now|before:+90 days', 'values' => 'present|array|max:80',
            'recipients' => 'required|array|min:1|max:8', 'recipients.*.role' => 'required|string|distinct',
            'recipients.*.name' => 'required|string|max:120', 'recipients.*.email' => 'required|email:rfc|max:254',
            'recipients.*.phone' => ['nullable', 'regex:/^\+[1-9][0-9]{7,14}$/D'], 'recipients.*.capacity' => 'required|string|max:160',
        ])->validate();

        return DB::transaction(function () use ($user, $data) {
            Access::authorize($user->fresh(), 'prepare');
            $draft = ! empty($data['draft_id']) ? SignatureRequest::whereKey($data['draft_id'])->lockForUpdate()->firstOrFail() : null;
            if ($draft) {
                Access::authorize($user->fresh(), 'prepare', $draft);
                Access::authorize($user->fresh(), 'documents.view', $draft);
                abort_unless($draft->status === 'draft' && $draft->sent_at === null && $draft->version === (int) $data['version'], 409, __('The draft changed. Reload before editing.'));
                abort_if(Invitation::where('request_id', $draft->id)->exists() || Acceptance::where('request_id', $draft->id)->exists(), 409);
            }
            $version = TemplateVersion::findOrFail($data['template_version_id']);
            $template = $version->template()->lockForUpdate()->firstOrFail();
            abort_if($template->archived_at !== null, 409, __('Archived templates cannot prepare new requests.'));
            [$contact, $company, $lead] = $this->parents($user, $data);
            $roles = $version->roles;
            abort_unless(count($data['recipients']) === count($roles) && empty(array_diff(array_column($roles, 'key'), array_column($data['recipients'], 'role'))), 422, __('Assign one named signer to each role.'));
            $method = $version->policy['method'] ?? 'sms';
            $destinations = array_map(fn ($r) => $method === 'sms' ? ($r['phone'] ?? '') : mb_strtolower($r['email']), $data['recipients']);
            if (in_array('', $destinations, true) || count(array_unique($destinations)) !== count($destinations)) {
                throw ValidationException::withMessages(['recipients' => __('Each signer needs a distinct verification destination.')]);
            }
            $values = $data['values'];
            foreach ($version->fields as $field) {
                if (! in_array($field['source'], ['sender', 'recipient'])) {
                    [$type, $key] = explode('.', $field['source'], 2);
                    $source = match ($type) {
                        'contact' => $contact, 'company' => $company, 'lead' => $lead, default => null
                    };
                    $values[$field['key']] = (string) ($source?->getAttribute($key) ?? '');
                }
            }
            $values = app(Fields::class)->values($version->fields, $values);
            $brand = Installation::settings();
            $attributes = [
                'template_version_id' => $version->id, 'contact_id' => $contact?->id, 'company_id' => $company?->id, 'lead_id' => $lead?->id,
                'created_by' => $draft->created_by ?? $user->id, 'title' => $data['title'] ?? $template->name, 'language' => $version->language,
                'status' => 'draft', 'expires_at' => $data['expires_at'] ?? now()->addDays(config('signatures.invitation_days', 7)),
                'frozen_values' => $values, 'source_sha256' => Artifact::findOrFail($version->artifact_id)->sha256,
                'frozen_config' => ['fields' => $version->fields, 'roles' => $roles, 'policy' => $version->policy,
                    'consent_text' => $version->consent_text, 'consent_version' => $version->consent_version, 'pages' => $version->readiness['pages'] ?? [],
                    'document_type' => $version->document_type, 'retention_years' => $version->retention_years,
                    'jurisdiction' => config('signatures.jurisdiction'),
                    'requires_specialist' => $version->requires_specialist, 'requires_timestamp' => $version->requires_timestamp,
                    'sender' => ['name' => $user->name, 'business' => $brand['name']], 'timezone' => $brand['timezone'],
                    'client_name' => $contact->name ?? $company->name, 'language' => $version->language,
                    'explanation' => empty($data['explanation']) ? null : ['asserted_by_id' => $user->id, 'asserted_by_name' => $user->name,
                        'recorded_at' => now()->utc()->toIso8601String(), ...array_intersect_key($data['explanation'], array_flip(['performed_at', 'method', 'language', 'summary']))]],
            ];
            if ($draft) {
                Recipient::where('request_id', $draft->id)->delete();
                $draft->update([...$attributes, 'version' => $draft->version + 1]);
                $request = $draft;
            } else {
                $request = SignatureRequest::create($attributes);
            }
            foreach ($roles as $role) {
                $r = collect($data['recipients'])->firstWhere('role', $role['key']);
                Recipient::create(['request_id' => $request->id, 'role' => $role['key'], 'name' => $r['name'], 'email' => mb_strtolower($r['email']),
                    'phone' => $r['phone'] ?? null, 'asserted_capacity' => $r['capacity'], 'signing_order' => $role['order'], 'verification_method' => $method, 'status' => 'waiting']);
            }
            app(Evidence::class)->append($request, $draft ? 'draft_revised' : 'prepared', ['template_version_id' => $version->id], actor: $user->id);
            if ($request->frozen_config['explanation'] !== null) {
                app(Evidence::class)->append($request, 'explanation_asserted', ['asserted_by_id' => $user->id, 'performed_at' => $data['explanation']['performed_at'], 'method' => $data['explanation']['method']], actor: $user->id);
            }

            // Return database defaults (including the draft's optimistic version) to every caller.
            return $request->refresh();
        });
    }

    private function parents($user, array $data): array
    {
        $contact = ! empty($data['contact_id']) ? Contact::whereKey($data['contact_id'])->lockForUpdate()->firstOrFail() : null;
        $company = ! empty($data['company_id']) ? Company::whereKey($data['company_id'])->lockForUpdate()->firstOrFail() : null;
        $lead = ! empty($data['lead_id']) ? Lead::whereKey($data['lead_id'])->lockForUpdate()->firstOrFail() : null;
        abort_unless($contact || $company, 422, __('Select a client profile.'));
        foreach (array_filter([$contact, $company, $lead]) as $parent) {
            Gate::forUser($user)->authorize('view', $parent);
        }
        if ($lead) {
            abort_unless(($contact === null || $lead->contact_id === $contact->id) && ($company === null || $lead->company_id === $company->id), 422);
        }
        if ($contact && $company) {
            abort_unless($contact->getAttribute('company_id') === $company->id, 422, __('The contact is not linked to this company.'));
        }

        return [$contact, $company, $lead];
    }

    public function issues(SignatureRequest $request): array
    {
        $issues = [];
        $retention = $request->frozen_config['retention_years'] ?? 0;
        try {
            $minimum = Retention::minimum($request->frozen_config['document_type'] ?? 'demo');
        } catch (\RuntimeException) {
            $minimum = 1;
            $issues[] = __('Configure the required document retention period.');
        }
        if (! is_int($retention) || $retention < $minimum || $retention > 100) {
            $issues[] = __('Configure the required document retention period.');
        }
        $method = $request->frozen_config['policy']['method'] ?? null;
        if (! in_array($method, ['sms', 'email'], true) || $request->recipients()->where('verification_method', '<>', $method)->exists()) {
            $issues[] = __('Select an explicit supported verification policy for every recipient.');
        }
        if ($request->status === 'draft' && $request->templateVersion->template->archived_at !== null) {
            $issues[] = __('This template has been archived.');
        }
        if (! app(Integrity::class)->ready()) {
            $issues[] = __('The application sealing key is not configured.');
        }
        if (! app(Pdf::class)->ready()) {
            $issues[] = __('The isolated PDF runtime is not ready.');
        }
        if (! app(MailGateway::class)->configured()) {
            $issues[] = __('Signing email delivery is not configured.');
        }
        if (($request->frozen_config['policy']['method'] ?? 'sms') === 'sms' && ! app(SmsGateway::class)->configured()) {
            $issues[] = __('The required SMS provider is not configured. Email is not a fallback.');
        }
        if (($request->frozen_config['requires_specialist'] ?? false) || ($request->frozen_config['requires_timestamp'] ?? false)) {
            $issues[] = __('This document requires an unconfigured specialist or trusted timestamp service.');
        }
        foreach ($request->frozen_config['roles'] ?? [] as $role) {
            if (! collect($request->frozen_config['fields'])->contains(fn ($f) => $f['source'] === 'recipient' && $f['role'] === $role['key'] && $f['type'] === 'signature' && $f['required'])) {
                $issues[] = __('Every recipient needs a required signature field.');
                break;
            }
        }
        if ($request->expires_at === null || $request->expires_at->isPast()) {
            $issues[] = __('The signing request has expired.');
        }

        return $issues;
    }

    public function send($user, string $id): SignatureRequest
    {
        return DB::transaction(function () use ($user, $id) {
            $request = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            Access::authorize($user->fresh(), 'send', $request);
            abort_unless($request->status === 'draft', 409);
            $request->templateVersion->template()->lockForUpdate()->firstOrFail();
            $issues = $this->issues($request);
            if ($issues) {
                throw ValidationException::withMessages(['request' => implode(' ', $issues)]);
            }
            $source = Artifact::findOrFail(TemplateVersion::findOrFail($request->template_version_id)->artifact_id);
            $bytes = app(Artifacts::class)->read($source);
            abort_unless(hash_equals($request->source_sha256, hash('sha256', $bytes)), 409);
            $frozen = app(Pdf::class)->render($bytes, $request->frozen_config['fields'], $request->frozen_values);
            app(Artifacts::class)->put($bytes, 'original', $request->id, null, 0);
            $artifact = app(Artifacts::class)->put($frozen, 'presented', $request->id, null, 0);
            $config = $request->frozen_config;
            $config['renderer'] = app(Pdf::class)->preflight();
            $config['sender'] = [...$config['sender'], 'id' => $user->id, 'name' => $user->name];
            $request->update(['frozen_config' => $config, 'initial_artifact_id' => $artifact->id, 'current_artifact_id' => $artifact->id, 'sent_at' => now(), 'status' => 'sent', 'version' => $request->version + 1]);
            app(Evidence::class)->append($request, 'sent', ['artifact_id' => $artifact->id, 'sha256' => $artifact->sha256], actor: $user->id);
            $first = Recipient::where('request_id', $id)->orderBy('signing_order')->lockForUpdate()->firstOrFail();
            $first->update(['status' => 'invited']);
            app(Deliveries::class)->queue($request, $first, 'invitation', 'initial');
            event(new RequestChanged($id, 'sent'));

            return $request;
        });
    }

    public function accept(SigningSession $session, #[\SensitiveParameter] array $input, #[\SensitiveParameter] array $technical = []): Acceptance
    {
        abort_unless($session->purpose === 'signing', 403);
        validator($input, ['values' => 'present|array|max:80', 'consent' => 'required|accepted', 'document_sha256' => 'required|string|size:64'])->validate();

        return DB::transaction(function () use ($session, $input, $technical) {
            $request = SignatureRequest::whereKey($session->request_id)->lockForUpdate()->firstOrFail();
            $session = SigningSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $recipient = Recipient::whereKey($session->recipient_id)->lockForUpdate()->firstOrFail();
            // Replays from this already-verified session return the same durable acceptance, even after transition.
            $existing = Acceptance::where('recipient_id', $recipient->id)->first();
            if ($existing && $existing->session_id === $session->id && hash_equals($existing->document_sha256, $input['document_sha256'])) {
                return $existing;
            }
            app(GuestAccess::class)->valid($session, true);
            $artifact = Artifact::findOrFail($request->current_artifact_id);
            abort_unless(hash_equals($artifact->sha256, $input['document_sha256']) && hash_equals($session->document_sha256, $artifact->sha256), 409, __('The presented document has changed. Verify again.'));
            abort_unless($recipient->status === 'verified', 409);
            $values = app(Fields::class)->values($request->frozen_config['fields'], $input['values'], $recipient->role);
            $this->checkRenderer($request);
            // Validate actual PDF overflow BEFORE acceptance; drawing/reading does not itself constitute assent.
            app(Pdf::class)->render(app(Artifacts::class)->read($artifact), $request->frozen_config['fields'], $values);
            $challenge = Challenge::where('session_id', $session->id)->whereNotNull('consumed_at')->latest('consumed_at')->firstOrFail();
            $receipt = ['schema' => 'base-signatures-acceptance-1', 'request_id' => $request->id, 'recipient_id' => $recipient->id,
                'name' => $recipient->name, 'role' => $recipient->role, 'asserted_capacity' => $recipient->asserted_capacity,
                'document_sha256' => $artifact->sha256, 'revision' => $request->revision, 'fields' => $values,
                'consent_text' => $request->frozen_config['consent_text'], 'consent_version' => $request->frozen_config['consent_version'],
                'verification_method' => $session->verification_method, 'verification_reference' => $challenge->id,
                'verification_key' => app(Integrity::class)->publicIdentity(),
                'verified_at' => $session->verified_at->utc()->toIso8601String(), 'accepted_at' => now()->utc()->toIso8601String()];
            $seal = app(Integrity::class)->seal($receipt);
            $acceptance = Acceptance::create(['request_id' => $request->id, 'recipient_id' => $recipient->id, 'artifact_id' => $artifact->id,
                'session_id' => $session->id, 'challenge_id' => $challenge->id, 'document_sha256' => $artifact->sha256, 'fields' => $values,
                'consent_text' => $receipt['consent_text'], 'consent_version' => $receipt['consent_version'], 'verification_method' => $session->verification_method,
                'accepted_at' => now(), 'receipt' => $receipt, 'seal' => $seal['seal'], 'key_id' => $seal['key_id']]);
            $recipient->update(['status' => 'signed', 'signed_at' => now()]);
            $remaining = Recipient::where('request_id', $request->id)->where('status', '<>', 'signed')->exists();
            $request->update(['status' => $remaining ? 'in_progress' : 'finalizing', 'version' => $request->version + 1,
                'retention_until' => now()->addYears((int) $request->frozen_config['retention_years'])]);
            app(Evidence::class)->append($request, 'accepted', ['acceptance_id' => $acceptance->id, 'artifact_id' => $artifact->id, 'sha256' => $artifact->sha256], $recipient->id, technical: $technical);
            $this->revoke($request->id, $recipient->id);
            AdvanceRequest::dispatch($request->id)->afterCommit();
            event(new RequestChanged($request->id, $request->status));

            return $acceptance;
        });
    }

    public function stop($user, string $id, string $state, ?string $reason = null): void
    {
        abort_unless(in_array($state, ['cancelled', 'expired']), 422);
        DB::transaction(function () use ($user, $id, $state, $reason) {
            $r = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($user !== null) {
                Access::authorize($user->fresh(), 'cancel', $r);
            } else {
                abort_unless(app(Modules::class)->enabled('signatures') && $state === 'expired' && $r->expires_at->isPast(), 409);
            }
            abort_unless(in_array($r->status, ['draft', ...self::ACTIVE]), 409, __('This request cannot be cancelled or expired in its current state.'));
            $r->update(['status' => $state, 'cancelled_at' => $state === 'cancelled' ? now() : null, 'version' => $r->version + 1]);
            Recipient::where('request_id', $id)->where('status', '<>', 'signed')->update(['status' => $state]);
            $this->revoke($id);
            app(Evidence::class)->append($r, $state, ['reason' => mb_substr($reason ?? '', 0, 500)], actor: $user?->id);
            event(new RequestChanged($id, $state));
        });
    }

    public function decline(SigningSession $session, string $reason = ''): void
    {
        abort_unless($session->purpose === 'signing', 403);
        DB::transaction(function () use ($session, $reason) {
            $r = SignatureRequest::whereKey($session->request_id)->lockForUpdate()->firstOrFail();
            app(GuestAccess::class)->valid($session, true);
            $recipient = Recipient::whereKey($session->recipient_id)->lockForUpdate()->firstOrFail();
            abort_unless($recipient->status === 'verified', 409);
            $recipient->update(['status' => 'declined', 'declined_at' => now()]);
            $r->update(['status' => 'declined', 'declined_at' => now(), 'version' => $r->version + 1]);
            $this->revoke($r->id);
            app(Evidence::class)->append($r, 'declined', ['reason' => mb_substr($reason, 0, 500)], $recipient->id);
            event(new RequestChanged($r->id, 'declined'));
        });
    }

    public function revoke(string $id, ?string $recipientId = null): void
    {
        $outbox = Delivery::where('request_id', $id)->whereIn('kind', ['invitation', 'reminder', 'verification'])->whereIn('status', ['pending', 'retry']);
        if ($recipientId !== null) {
            $outbox->where('recipient_id', $recipientId);
        }
        $outbox->update(['status' => 'suppressed', 'secret_payload' => null]);
        foreach ([Invitation::class, SigningSession::class, Challenge::class] as $model) {
            $q = $model::where('request_id', $id)->whereNull('revoked_at');
            if ($recipientId !== null) {
                $q->where('recipient_id', $recipientId);
            }
            $q->update(['revoked_at' => now()]);
        }
    }

    public function checkRenderer(SignatureRequest $request): void
    {
        $frozen = $request->frozen_config['renderer'] ?? null;
        abort_unless(is_array($frozen) && hash_equals(hash('sha256', Integrity::canonical($frozen)), hash('sha256', Integrity::canonical(app(Pdf::class)->preflight()))), 409, __('The pinned PDF runtime changed. Restore it before continuing this request.'));
    }

    public function remind($user, string $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $r = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            Access::authorize($user->fresh(), 'remind', $r);
            abort_unless(in_array($r->status, self::ACTIVE) && $r->expires_at->isFuture(), 409);
            $recipient = Recipient::where('request_id', $id)->whereIn('status', ['invited', 'verified'])->orderBy('signing_order')->lockForUpdate()->firstOrFail();
            $last = Delivery::where('recipient_id', $recipient->id)->whereIn('kind', ['invitation', 'reminder'])->latest('created_at')->first();
            abort_if($last && $last->created_at->gt(now()->subSeconds(config('signatures.otp_resend_seconds', 60))), 429, __('Please wait before resending.'));
            $this->revoke($id, $recipient->id);
            $recipient->update(['status' => 'invited', 'verified_at' => null]);
            $r->update(['version' => $r->version + 1]);
            app(Evidence::class)->append($r, 'reminder_requested', [], $recipient->id, $user->id);
            app(Deliveries::class)->queue($r, $recipient, 'reminder', 'manual-'.$r->version, actorId: $user->id);
        });
    }

    public function reissue($user, string $id): SignatureRequest
    {
        return DB::transaction(function () use ($user, $id) {
            $old = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            Access::authorize($user->fresh(), 'prepare', $old);
            Access::authorize($user->fresh(), 'documents.view', $old);
            abort_if(in_array($old->status, [...self::ACTIVE, 'finalizing']), 409, __('Cancel the pending request before preparing a replacement. Prior signatures and history are retained.'));
            $senderFields = array_column(array_filter($old->frozen_config['fields'], fn ($f) => $f['source'] === 'sender'), 'key');
            $r = $this->prepare($user, ['template_version_id' => $old->template_version_id, 'title' => $old->title,
                'contact_id' => $old->contact_id, 'company_id' => $old->company_id, 'lead_id' => $old->lead_id,
                'values' => array_intersect_key($old->frozen_values, array_flip($senderFields)),
                'recipients' => Recipient::where('request_id', $old->id)->orderBy('signing_order')->get()->map(fn ($p) => ['role' => $p->role, 'name' => $p->name, 'email' => $p->email, 'phone' => $p->phone, 'capacity' => $p->asserted_capacity])->all()]);
            $r->update(['replaces_request_id' => $old->id]);
            app(Evidence::class)->append($r, 'reissued', ['replaces_request_id' => $old->id], actor: $user->id);

            return $r;
        });
    }

    public function resendCopy($user, string $id, string $recipientId): void
    {
        DB::transaction(function () use ($user, $id, $recipientId) {
            $r = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            Access::authorize($user, 'send', $r);
            Access::authorize($user, 'documents.view', $r);
            abort_unless($r->status === 'completed', 409);
            $p = Recipient::where('request_id', $id)->whereKey($recipientId)->where('status', 'signed')->lockForUpdate()->firstOrFail();
            $last = Delivery::where('recipient_id', $p->id)->where('kind', 'copy')->latest('created_at')->first();
            abort_if($last && $last->created_at->gt(now()->subSeconds(config('signatures.otp_resend_seconds', 60))), 429, __('Please wait before resending.'));
            Invitation::where('recipient_id', $p->id)->where('purpose', 'copy')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            SigningSession::where('recipient_id', $p->id)->where('purpose', 'copy')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            Challenge::where('recipient_id', $p->id)->whereHas('session', fn ($q) => $q->where('purpose', 'copy'))->whereNull('revoked_at')->update(['revoked_at' => now()]);
            Delivery::where('recipient_id', $p->id)->where('kind', 'copy')->whereIn('status', ['pending', 'retry'])->update(['status' => 'suppressed', 'secret_payload' => null]);
            $r->update(['version' => $r->version + 1]);
            app(Evidence::class)->append($r, 'completed_copy_requested', [], $p->id, $user->id);
            app(Deliveries::class)->queue($r, $p, 'copy', 'manual-'.$r->version, actorId: $user->id);
        });
    }
}
