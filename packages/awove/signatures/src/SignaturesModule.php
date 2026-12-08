<?php

namespace Awove\Signatures;

use Awove\Core\Contracts\IdentityPanel;
use Awove\Core\Contracts\IdentityPanelContributor;
use Awove\Core\Contracts\LeadPanel;
use Awove\Core\Contracts\Module;
use Awove\Core\Contracts\NavigationItem;
use Awove\Core\Contracts\RecordTableContributor;
use Awove\Core\Contracts\ReminderContributor;
use Awove\Core\Installation;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;

class SignaturesModule implements IdentityPanelContributor, Module, RecordTableContributor, ReminderContributor
{
    public function id(): string
    {
        return 'signatures';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function contract(): int
    {
        return 1;
    }

    public function dependencies(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ['signatures.view.own', 'signatures.view.all', 'signatures.templates.manage', 'signatures.prepare',
            'signatures.send', 'signatures.remind', 'signatures.cancel', 'signatures.documents.view',
            'signatures.evidence.export', 'signatures.settings'];
    }

    public function navigation(): array
    {
        return [new NavigationItem(Installation::manifest()['module_labels']['signatures'] ?? __('Signatures'), '/signatures', 'signatures.view.own', ['signatures.view.all'])];
    }

    public function panels(): array
    {
        return [new LeadPanel('signatures.documents', __('Signatures and agreements'), 'Signatures/Documents', '/signatures/leads/{lead}', 'signatures.view.own', ['signatures.view.all'])];
    }

    public function identityPanels($user, Contact|Company $identity): array
    {
        if (! Access::available($user)) {
            return [];
        }
        $type = $identity instanceof Contact ? 'contacts' : 'companies';

        return [new IdentityPanel('signatures.documents', __('Signatures and agreements'), 'Signatures/Documents', '/signatures/identities/'.$type.'/'.$identity->id, 'signatures.view.own', ['signatures.view.all'])];
    }

    public function tableIds(): array
    {
        return ['signatures.requests', 'signatures.templates'];
    }

    public function tableColumns(string $table, $user): array
    {
        return app(Tables::class)->columns($table, $user);
    }

    public function tableDefaults(string $table): array
    {
        return $table === 'signatures.templates' ? ['name', 'version', 'language', 'document_type', 'archived_at']
            : ['title', 'client', 'status', 'outstanding_signer', 'sent_at', 'expires_at', 'delivery_issues'];
    }

    public function reminderSources(): array
    {
        return [new SignatureNotices];
    }
}
