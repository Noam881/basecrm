<?php

namespace Awove\Signatures;

use Awove\Core\Access as CoreAccess;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Core\Tables\Query;
use Awove\Signatures\Contracts\SmsGateway;
use Awove\Signatures\Jobs\AdvanceRequest;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Evidence;
use Awove\Signatures\Services\Exports;
use Awove\Signatures\Services\Fields;
use Awove\Signatures\Services\Integrity;
use Awove\Signatures\Services\MailGateway;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Templates;
use Awove\Signatures\Services\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class StaffController
{
    public function index(Request $r)
    {
        Access::authorize($r->user(), 'view');

        return Inertia::render('Signatures/Index', ['mode' => 'requests', 'table' => $this->requestTable($r), 'can' => $this->capabilities($r), 'readiness' => $this->readiness()]);
    }

    public function templates(Request $r)
    {
        $this->templateAccess($r);
        $table = app(Query::class)->run(Template::query(), 'signatures.templates', $r);
        $table['page']->through(fn ($t) => ['id' => $t->id, 'cells' => $t->cells, 'record_url' => '/signatures/templates/'.$t->id, 'record_link_column' => 'name']);

        return Inertia::render('Signatures/Index', ['mode' => 'templates', 'table' => $table, 'can' => $this->capabilities($r), 'readiness' => $this->readiness(), 'defaults' => ['retention_years' => config('signatures.default_retention_years', 1)]]);
    }

    public function createTemplate(Request $r, Templates $templates)
    {
        $r->validate(['file' => 'required|file']);
        $t = $templates->create($r->user(), $r->all(), $r->file('file'));

        return redirect('/signatures/templates/'.$t->id);
    }

    public function template(Request $r, int $template)
    {
        $this->templateAccess($r);
        $t = Template::findOrFail($template);
        $r->validate(['version_id' => 'nullable|integer|min:1']);
        $v = $t->versions()->whereKey($r->input('version_id', $t->current_version_id))->firstOrFail();

        return Inertia::render('Signatures/Template', ['template' => $t->only(['id', 'name', 'archived_at']), 'version' => $this->versionData($v), 'versions' => $t->versions()->get(['id', 'version']), 'can' => $this->capabilities($r), 'sourceOptions' => array_map(fn ($key) => ['key' => $key, 'label' => __(['sender' => 'Entered by sender', 'recipient' => 'Completed by recipient', 'contact.name' => 'Contact name', 'contact.email' => 'Contact email', 'contact.phone' => 'Contact phone', 'company.name' => 'Company name', 'company.email' => 'Company email', 'company.phone' => 'Company phone', 'company.registration_number' => 'Company registration number', 'lead.title' => 'Opportunity title'][$key])], Fields::SOURCES)]);
    }

    public function newVersion(Request $r, int $template, Templates $templates)
    {
        $r->validate(['file' => 'nullable|file']);
        $v = $templates->version($r->user(), Template::findOrFail($template), $r->all(), $r->file('file'));

        return redirect('/signatures/templates/'.$template.'?version_id='.$v->id);
    }

    public function duplicate(Request $r, int $template, Templates $templates)
    {
        $t = $templates->duplicate($r->user(), Template::findOrFail($template));

        return redirect('/signatures/templates/'.$t->id);
    }

    public function archive(Request $r, int $template, Templates $templates)
    {
        $templates->archive($r->user(), Template::findOrFail($template));

        return redirect('/signatures/templates/'.$template);
    }

    public function templatePage(Request $r, int $template, int $version, int $page)
    {
        $this->templateAccess($r);
        $v = TemplateVersion::where('template_id', $template)->findOrFail($version);
        abort_unless($page >= 1 && $page <= count($v->readiness['pages']), 404);

        return $this->privateBytes(app(Pdf::class)->preview(app(Artifacts::class)->read($v->artifact), $page), 'image/png');
    }

    public function prepare(Request $r)
    {
        Access::authorize($r->user(), 'prepare');
        $r->validate(['template_version_id' => 'nullable|integer|min:1', 'contact_id' => 'nullable|integer|min:1', 'company_id' => 'nullable|integer|min:1', 'lead_id' => 'nullable|integer|min:1', 'draft_id' => 'nullable|uuid']);
        $draft = $r->filled('draft_id') ? Access::requests($r->user())->findOrFail($r->input('draft_id')) : null;
        if ($draft !== null) {
            Access::authorize($r->user(), 'prepare', $draft);
            Access::authorize($r->user(), 'documents.view', $draft);
            abort_unless($draft->status === 'draft', 409, __('Only unsent drafts can be edited.'));
        }
        $parents = Access::parent($r->user(), $draft === null ? ($r->integer('contact_id') ?: null) : $draft->contact_id, $draft === null ? ($r->integer('company_id') ?: null) : $draft->company_id, $draft === null ? ($r->integer('lead_id') ?: null) : $draft->lead_id);
        $versions = TemplateVersion::whereHas('template', fn ($q) => $q->whereNull('archived_at')->whereColumn('current_version_id', 'signature_template_versions.id'))->with('template')->orderBy('template_id')->get();
        $selectedId = $r->integer('template_version_id') ?: $draft?->template_version_id;
        $selected = $selectedId ? TemplateVersion::with('template')->findOrFail($selectedId) : null;
        abort_if($draft === null && $selected !== null && $selected->template->archived_at !== null, 409);
        $version = $selected ? $this->versionData($selected) : null;
        if ($version) {
            $mapping = ['contact' => $parents['contact'], 'company' => $parents['company'], 'lead' => $parents['lead']];
            $version['prefill_values'] = [];
            foreach ($selected->fields as $field) {
                if (str_contains($field['source'], '.')) {
                    [$type, $key] = explode('.', $field['source'], 2);
                    $version['prefill_values'][$field['key']] = $mapping[$type]?->getAttribute($key);
                }
            }
        }

        $senderKeys = $selected === null ? [] : array_column(array_filter($selected->fields, fn ($f) => $f['source'] === 'sender'), 'key');

        return Inertia::render('Signatures/Prepare', ['versions' => $versions->map(fn ($v) => ['id' => $v->id, 'name' => $v->template->name, 'label' => $v->template->name.' · '.$v->version]), 'selectedVersion' => $version, 'contact' => $parents['contact']?->only(['id', 'name', 'email', 'phone', 'company_id']), 'company' => $parents['company']?->only(['id', 'name', 'email', 'phone', 'registration_number']), 'lead' => $parents['lead']?->only(['id', 'title']), 'can' => $this->capabilities($r), 'readiness' => $this->readiness(), 'defaults' => ['invitation_days' => config('signatures.invitation_days', 7)],
            'draft' => $draft === null ? null : [...$draft->only(['id', 'version', 'title', 'expires_at']),
                'values' => array_intersect_key($draft->frozen_values ?? [], array_flip($senderKeys)),
                'explanation' => $draft->frozen_config['explanation'] ?? null,
                'recipients' => $draft->recipients->map(fn ($p) => [...$p->only(['role', 'name', 'email', 'phone']), 'capacity' => $p->asserted_capacity])]]);
    }

    public function identities(Request $r)
    {
        Access::authorize($r->user(), 'prepare');
        $data = $r->validate(['type' => ['required', Rule::in(['contacts', 'companies'])], 'q' => 'nullable|string|max:160']);
        $model = $data['type'] === 'contacts' ? Contact::class : Company::class;
        $q = CoreAccess::identities($r->user(), $model);
        if (filled($data['q'] ?? null)) {
            $needle = '%'.addcslashes($data['q'], '%_\\').'%';
            $q->where(fn ($q) => $q->where('name', 'ilike', $needle)->orWhere('email', 'ilike', $needle)->orWhere('phone', 'ilike', $needle));
        }

        return response()->json(['options' => $q->orderBy('name')->limit(30)->get($data['type'] === 'contacts' ? ['id', 'name', 'email', 'phone', 'company_id'] : ['id', 'name', 'email', 'phone', 'registration_number'])])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $r, Workflow $workflow)
    {
        $record = $workflow->prepare($r->user(), $r->all());

        return redirect('/signatures/requests/'.$record->id);
    }

    public function show(Request $r, string $id)
    {
        $s = SignatureRequest::findOrFail($id);
        Access::view($r->user(), $s);
        $can = $this->capabilities($r, $s);
        $config = $s->frozen_config;
        $recipients = $s->recipients;
        $issues = $s->status === 'draft' ? app(Workflow::class)->issues($s) : [];
        $v = $s->templateVersion;
        $data = [...$s->only(['id', 'title', 'status', 'version', 'created_at', 'sent_at', 'expires_at', 'completed_at', 'language', 'legal_hold', 'retention_until']),
            'client' => ['name' => $config['client_name'] ?? $s->company?->getAttribute('name') ?? $s->contact?->getAttribute('name')], 'template' => ['name' => $v->template->name, 'version' => $v->version],
            'recipients' => $recipients->map(fn ($p) => [...$p->only(['id', 'role', 'name', 'email', 'phone', 'status', 'signed_at', 'verified_at', 'verification_method']), 'order' => $p->signing_order, 'capacity' => $p->asserted_capacity]),
            'events' => $s->events->map(fn ($e) => [...$e->only(['id', 'event', 'created_at']), 'summary' => __($this->eventLabel($e->event)), 'result' => __(['success' => 'Recorded', 'denied' => 'Not approved', 'failed' => 'Needs attention'][$e->result] ?? 'Recorded'), 'actor' => $e->actor_id ? ['name' => config('auth.providers.users.model')::find($e->actor_id)?->name] : null]),
            'deliveries' => $s->deliveries->map(fn ($d) => [...$d->only(['id', 'kind', 'status', 'created_at']), 'recipient_name' => $recipients->firstWhere('id', $d->recipient_id)?->name, 'issue' => in_array($d->status, ['failed', 'bounced']) ? 'Delivery needs attention. Check the recipient details before retrying.' : null]),
            'artifacts' => $can['view_documents'] ? $s->artifacts()->where('mime_type', 'application/pdf')->get()->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'created_at' => $a->created_at, 'download_url' => '/signatures/requests/'.$id.'/artifacts/'.$a->id]) : [],
            'readiness' => ['can_send' => $s->status === 'draft' && $issues === [], 'issues' => $s->status === 'draft' ? $issues : []],
            'consent_text' => $config['consent_text'] ?? '', 'consent_version' => $config['consent_version'] ?? '',
            'fields' => $can['view_documents'] ? ($config['fields'] ?? []) : [], 'values' => $can['view_documents'] ? $s->frozen_values : [],
            'explanation' => $can['view_documents'] && ! empty($config['explanation']) ? [...array_intersect_key($config['explanation'], array_flip(['performed_at', 'method', 'language', 'summary', 'recorded_at'])), 'actor_name' => $config['explanation']['asserted_by_name'] ?? null] : null,
            'pages' => $can['view_documents'] ? array_map(fn ($p) => [...$p, 'image_url' => '/signatures/requests/'.$id.'/pages/'.$p['page'].'?revision='.$s->revision], $config['pages'] ?? []) : [],
            'previous_request_url' => $s->replaces_request_id && Access::requests($r->user())->whereKey($s->replaces_request_id)->exists() ? '/signatures/requests/'.$s->replaces_request_id : null,
            'replacement_request_url' => ($replacement = Access::requests($r->user())->where('replaces_request_id', $id)->latest('created_at')->first()) ? '/signatures/requests/'.$replacement->id : null,
            'export_url' => $can['evidence'] && $s->status === 'completed' ? '/signatures/requests/'.$id.'/export' : null];

        return Inertia::render('Signatures/Show', ['request' => $data, 'can' => $can]);
    }

    public function action(Request $r, string $id, string $action, Workflow $workflow)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'reason' => 'nullable|string|max:2000', 'reviewed' => 'sometimes|boolean', 'recipient_id' => ($action === 'copy' ? 'required' : 'nullable').'|uuid']);
        $next = DB::transaction(function () use ($r, $id, $action, $workflow, $data) {
            $s = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            Access::view($r->user(), $s);
            abort_unless($s->version === (int) $data['version'], 409, __('The request changed. Reload before continuing.'));
            if ($action === 'send') {
                abort_unless($data['reviewed'] ?? false, 422, __('Review the document and recipients before sending.'));
                $workflow->send($r->user(), $id);
            } elseif ($action === 'remind') {
                $workflow->remind($r->user(), $id);
            } elseif ($action === 'cancel') {
                abort_unless(filled($data['reason'] ?? null), 422, __('A reason is required.'));
                $workflow->stop($r->user(), $id, 'cancelled', $data['reason']);
            } elseif ($action === 'reissue') {
                abort_unless(filled($data['reason'] ?? null), 422, __('A reason is required.'));

                return $workflow->reissue($r->user(), $id)->id;
            } elseif ($action === 'retry') {
                Access::authorize($r->user(), 'send', $s);
                abort_unless(in_array($s->status, ['in_progress', 'finalizing']), 409);
                AdvanceRequest::dispatch($id)->afterCommit();
            } elseif ($action === 'copy') {
                $workflow->resendCopy($r->user(), $id, $data['recipient_id']);
            } else {
                abort(404);
            }

            return $id;
        });

        return redirect('/signatures/requests/'.$next);
    }

    public function requestPage(Request $r, string $id, int $page)
    {
        $s = SignatureRequest::findOrFail($id);
        Access::authorize($r->user(), 'documents.view', $s);
        abort_unless($page >= 1 && $page <= count($s->frozen_config['pages']), 404);
        $bytes = $s->current_artifact_id ? app(Artifacts::class)->read($s->currentArtifact) : app(Pdf::class)->render(app(Artifacts::class)->read($s->templateVersion->artifact), $s->frozen_config['fields'], $s->frozen_values);

        $preview = app(Pdf::class)->preview($bytes, $page);
        Access::authorize($r->user(), 'documents.view', $s->fresh());

        return $this->privateBytes($preview, 'image/png');
    }

    public function artifact(Request $r, string $id, string $artifact)
    {
        $s = SignatureRequest::findOrFail($id);
        Access::authorize($r->user(), 'documents.view', $s);
        $a = $s->artifacts()->where('mime_type', 'application/pdf')->findOrFail($artifact);
        $bytes = app(Artifacts::class)->read($a);
        Access::authorize($r->user(), 'documents.view', $s->fresh());

        return $this->privateBytes($bytes, 'application/pdf')->header('Content-Disposition', 'attachment; filename="agreement-'.$s->id.'-'.$a->revision.'.pdf"');
    }

    public function export(Request $r, string $id, Exports $exports)
    {
        return $exports->download($r->user(), SignatureRequest::findOrFail($id));
    }

    public function hold(Request $r, string $id)
    {
        $data = $r->validate(['legal_hold' => 'required|boolean', 'version' => 'required|integer|min:1']);
        DB::transaction(function () use ($r, $id, $data) {
            $s = SignatureRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            $u = Access::authorize($r->user(), 'settings', $s);
            abort_unless($s->version === (int) $data['version'], 409);
            if ($s->legal_hold !== (bool) $data['legal_hold']) {
                $s->update(['legal_hold' => (bool) $data['legal_hold'], 'version' => $s->version + 1]);
                app(Evidence::class)->append($s, $data['legal_hold'] ? 'legal_hold_placed' : 'legal_hold_released', actor: $u->id);
            }
        });

        return redirect('/signatures/requests/'.$id);
    }

    public function identityPanel(Request $r, string $type, int $identity)
    {
        Access::identity($r->user(), $type, $identity);
        $field = $type === 'contacts' ? 'contact_id' : 'company_id';

        return response()->json(['table' => $this->requestTable($r, [$field => $identity]), 'can_prepare' => Access::can($r->user(), 'prepare'), 'prepare_url' => '/signatures/prepare?'.$field.'='.$identity])->header('Cache-Control', 'no-store, private');
    }

    public function leadPanel(Request $r, int $lead)
    {
        Access::authorize($r->user(), 'view');
        Access::parent($r->user(), leadId: $lead);

        return response()->json(['table' => $this->requestTable($r, ['lead_id' => $lead]), 'can_prepare' => Access::can($r->user(), 'prepare'), 'prepare_url' => '/signatures/prepare?lead_id='.$lead])->header('Cache-Control', 'no-store, private');
    }

    private function requestTable(Request $r, array $where = []): array
    {
        $table = app(Query::class)->run(Access::requests($r->user())->where($where), 'signatures.requests', $r);
        $table['page']->through(fn ($s) => ['id' => $s->id, 'cells' => $s->cells, 'record_url' => '/signatures/requests/'.$s->id, 'record_link_column' => 'title']);

        return $table;
    }

    private function templateAccess(Request $r): void
    {
        Access::authorize($r->user(), 'view');
        abort_unless(Access::can($r->user(), 'templates.manage') || Access::can($r->user(), 'prepare'), 403);
    }

    private function versionData(TemplateVersion $v): array
    {
        $issues = app(Templates::class)->issues($v);
        if (($v->policy['method'] ?? 'sms') === 'sms' && ! app(SmsGateway::class)->configured()) {
            $issues[] = __('The required SMS provider is not configured. Email is not a fallback.');
        }
        if ($v->requires_specialist || $v->requires_timestamp) {
            $issues[] = __('This document requires an unconfigured specialist or trusted timestamp service.');
        }
        $issues = array_values(array_unique([...$issues, ...$this->readiness()['issues']]));

        return [...$v->only(['id', 'version', 'language', 'consent_text', 'consent_version', 'document_type', 'retention_years', 'requires_specialist', 'requires_timestamp', 'roles', 'fields']), 'template_id' => $v->template_id, 'verification_policy' => $v->policy['method'], 'pages' => array_map(fn ($p) => [...$p, 'image_url' => '/signatures/templates/'.$v->template_id.'/versions/'.$v->id.'/pages/'.$p['page']], $v->readiness['pages']), 'ready' => $issues === [], 'issues' => $issues];
    }

    private function readiness(): array
    {
        $issues = [];
        if (! app(Integrity::class)->ready()) {
            $issues[] = __('The application sealing key is not configured.');
        }
        if (! app(Pdf::class)->ready()) {
            $issues[] = __('The isolated PDF runtime is not ready.');
        }
        if (! app(MailGateway::class)->configured()) {
            $issues[] = __('Signing email delivery is not configured.');
        }

        return ['can_send' => $issues === [], 'issues' => $issues];
    }

    private function capabilities(Request $r, ?SignatureRequest $record = null): array
    {
        $can = [];
        foreach (['templates' => 'templates.manage', 'prepare' => 'prepare', 'send' => 'send', 'remind' => 'remind', 'cancel' => 'cancel', 'evidence' => 'evidence.export', 'view_documents' => 'documents.view', 'settings' => 'settings'] as $name => $ability) {
            $can[$name] = Access::can($r->user(), $ability, $record);
        }
        $can['reissue'] = $can['prepare'] && $can['view_documents'] && $record !== null && ! in_array($record->status, ['sent', 'in_progress', 'finalizing']);

        return $can;
    }

    private function eventLabel(string $event): string
    {
        return [
            'prepared' => 'Draft prepared', 'draft_revised' => 'Draft updated', 'sent' => 'Invitations sent',
            'invitation_accessed' => 'Invitation opened', 'verification_requested' => 'Verification requested',
            'verification_failed' => 'Verification attempt declined', 'verified' => 'Recipient verified', 'accepted' => 'Signature recorded',
            'completed' => 'Agreement completed', 'declined' => 'Signing declined', 'expired' => 'Signing expired',
            'cancelled' => 'Signing cancelled', 'reissued' => 'Replacement draft prepared', 'reminder_requested' => 'Reminder requested',
            'revision_prepared' => 'Document revision prepared', 'finalization_failed' => 'Signing finalization needs attention',
            'delivery_accepted' => 'Invitation accepted by delivery provider', 'delivery_delivered' => 'Message delivered',
            'delivery_failed' => 'Signing delivery failed', 'delivery_bounced' => 'Message bounced', 'delivery_complained' => 'Message reported as spam',
            'legal_hold_placed' => 'Legal hold placed', 'legal_hold_released' => 'Legal hold released', 'explanation_asserted' => 'Explanation recorded by staff',
        ][$event] ?? 'Activity recorded';
    }

    private function privateBytes(string $bytes, string $mime)
    {
        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
