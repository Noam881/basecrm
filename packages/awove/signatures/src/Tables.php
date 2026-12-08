<?php

namespace Awove\Signatures;

use Awove\Core\Tables\Column;

final class Tables
{
    public function columns(string $table, $actor): array
    {
        if (! Access::available($actor)) {
            return [];
        }
        $user = Access::user($actor);
        if ($table === 'signatures.templates') {
            if (! ($user->can('signatures.templates.manage') || $user->can('signatures.prepare'))) {
                return [];
            }
            $t = 'signature_templates';

            return [new Column('name', 'Template', "$t.name", width: 280), new Column('version', 'Version', "$t.version", 'number'),
                new Column('language', 'Language', "$t.language"),
                new Column('document_type', 'Document type', "(SELECT document_type FROM signature_template_versions WHERE id=$t.current_version_id)"),
                new Column('created_by', 'Created by', "(SELECT name FROM users WHERE id=$t.created_by)"),
                new Column('created_at', 'Created', "$t.created_at", 'datetime'),
                new Column('archived_at', 'Archived', "$t.archived_at", 'datetime')];
        }
        if ($table !== 'signatures.requests') {
            return [];
        }
        $t = 'signature_requests';
        $statuses = ['draft' => 'Draft', 'sent' => 'Sent', 'in_progress' => 'In progress', 'finalizing' => 'Finalizing',
            'completed' => 'Completed', 'declined' => 'Declined', 'expired' => 'Expired', 'cancelled' => 'Cancelled'];
        $choices = array_map(fn ($value, $label) => ['value' => $value, 'label' => __($label)], array_keys($statuses), array_values($statuses));

        return [new Column('title', 'Document', "$t.title", width: 280),
            new Column('client', 'Client', "COALESCE((SELECT name FROM crm_companies WHERE id=$t.company_id),(SELECT name FROM crm_contacts WHERE id=$t.contact_id))", width: 240),
            new Column('template', 'Template', "(SELECT st.name FROM signature_template_versions v JOIN signature_templates st ON st.id=v.template_id WHERE v.id=$t.template_version_id)", width: 240),
            new Column('related_record', 'Related opportunity', "(SELECT title FROM crm_leads WHERE id=$t.lead_id)", width: 240),
            new Column('sender', 'Sender', "COALESCE($t.frozen_config->'sender'->>'name',(SELECT name FROM users WHERE id=$t.created_by))"),
            new Column('status', 'Status', "$t.status", 'select', options: $choices),
            new Column('required_signers', 'Required signers', "(SELECT COUNT(*) FROM signature_recipients WHERE request_id=$t.id AND required=true)", 'number'),
            new Column('outstanding_signer', 'Outstanding signer', "(SELECT name FROM signature_recipients WHERE request_id=$t.id AND status IN ('waiting','invited','verified') ORDER BY signing_order LIMIT 1)", width: 240),
            new Column('sent_at', 'Date sent', "$t.sent_at", 'datetime'), new Column('expires_at', 'Expiry', "$t.expires_at", 'datetime'),
            new Column('completed_at', 'Completed', "$t.completed_at", 'datetime'),
            new Column('delivery_issues', 'Delivery issues', "(SELECT COUNT(*) FROM signature_deliveries WHERE request_id=$t.id AND status IN ('failed','bounced'))", 'number'),
            new Column('legal_hold', 'Legal hold', "$t.legal_hold", 'boolean'), new Column('retention_until', 'Retain until', "$t.retention_until", 'datetime'),
            new Column('last_error_code', 'Processing issue', "$t.last_error_code", width: 240),
            new Column('created_at', 'Created', "$t.created_at", 'datetime'), new Column('updated_at', 'Last updated', "$t.updated_at", 'datetime'),
            new Column('version', 'Version', "$t.version", 'number')];
    }
}
