# Signatures

Optional installation-scoped module for immutable PDF templates, sequential named-recipient signing, private artifacts and evidence exports. It remains disabled until its module ID is selected in an installation manifest. Disabling hides navigation, panels, tables and HTTP actions without erasing retained records. Core remains independent of this package.

## Access

Every staff action requires an active verified user, enabled module and `signatures.view.own` or `signatures.view.all`. Own visibility follows `created_by`; all visibility still intersects the current Core IdentityPolicy and LeadPolicy for every linked parent. Arbitrary optional-business links are reserved but denied until their owning module supplies an access adapter.

| Permission | Capability |
| --- | --- |
| `signatures.view.own` / `signatures.view.all` | View scoped request metadata and activity |
| `signatures.templates.manage` | Create immutable template versions, duplicate and archive templates |
| `signatures.prepare` | Select templates, resolve accessible CRM values and prepare requests/replacements |
| `signatures.send` | Review and send a draft; retry final document processing |
| `signatures.remind` | Rotate the outstanding invitation and revoke prior sessions before reminding |
| `signatures.cancel` | Cancel pending work while preserving existing acceptances |
| `signatures.documents.view` | Read request document values, page previews and PDF artifacts |
| `signatures.evidence.export` | Export completed document/evidence packages |
| `signatures.settings` | Place or release an audited legal hold |

Templates contain no customer values and can be previewed by template managers or request preparers. Request previews and artifact downloads separately require document access. Invitation/session/challenge credentials and encrypted raw technical context never appear in ordinary staff tables or history.

## Persistence and processing

Eleven `signature_*` tables keep mutable workflow state separate from immutable template versions, artifacts, individual acceptances and ordered evidence. PostgreSQL rejects updates/deletions of immutable records and post-send changes to request material or recipient identity. All retained relationships use restrictive foreign keys. Schema rollback intentionally refuses to discard retained evidence.

Only unsent drafts can be edited through the shared preparation form with optimistic version checks; corrections after send require a linked replacement.

Source and revision bytes are authenticated-encrypted in private storage and independently SHA-256 verified on every read. Signed documents retain their frozen template, consent, values, identities and verification method. Corrections create linked replacement requests. Completing document generation can retry without asking a recipient to accept again.

The Catalog and shared DataTable provide search, saved views, filters, sorting, column selection and reorder. Contact/company/lead profile extensions reuse the same request table. Core reminder contributors expose scoped completion, decline, expiry, delivery and finalization notices.

See [operational dependencies](../../../docs/signatures-dependencies.md) and [implementation guide](../../../docs/signatures.md) for PDF isolation, SMS/email policy, key protection, exports, recovery and legal assurance limits. Production sending requires an isolated PDF runtime, private storage, reviewed templates/policy, sealing keys, working mail and the explicitly selected recipient verification channel. There is no automatic SMS-to-email fallback.

Configured retention never causes automatic deletion. Brokerage/exclusivity categories require at least seven years in this module; the applicable policy still needs review. Legal hold blocks retention disposal. A disabled module retains an administrator-authorized CLI export path; ordinary HTTP recovery never bypasses module/access checks.

## Independent concurrency check

From the repository root, `php tests/Concurrency/signatures-race.php` exercises five genuine two-process PostgreSQL contention cases: duplicate acceptance, both cancellation/signing orders, expiry/signing, and the recipient acceptance unique index. It accepts only the dedicated local `.env.testing` PostgreSQL source, creates a nonce scratch database through the local Docker test container, uses synthetic transports and PDF fixtures, and removes that database afterward. It never migrates or writes `base_test` and can run alongside the normal backend suite. It requires `pcntl`, Sodium and the local test PostgreSQL container. PDF rendering and preservation are separately verified with the actual worker.

## Invalidate restored access before reopening

After restoring database, private ciphertext and separately protected keys, keep the application in maintenance mode and workers/scheduler paused. Run `php artisan signatures:invalidate-restored-access --confirm-installation=<exact-installation-id> --actor=<administrator-email>` from the restored installation. The existing active, verified Administrator must have both `settings.manage` and `signatures.settings`. The command also works while this module is disabled and provides counts without credentials. It revokes restored invitations, sessions and challenges, suppresses pending/retry/sending deliveries and clears their secrets, and appends one `auth_reset_after_restore` event per changed request. Agreement states, artifacts and acceptances remain intact. Rerunning is safe and does not repeat unchanged audit events. Complete recovery verification before bringing the application and workers back online; issue fresh access through the normal workflow.
