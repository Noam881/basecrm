# Signatures — implementation record

Optional transactional module `signatures`, Hebrew label **חתימות**. Core contacts, companies, Leads, access policies, installation manifests, mail/queues, localization, shared tables and Material 3 primitives remain authoritative. This is separate from Marketing and from the credentials Vault. It introduces no tenancy or CRM authentication replacement.

## Decisions and boundaries

- One uploaded PDF and immutable template version per request; named sequential recipients, including an optional business countersigner represented by a separate required role.
- Sender fields settle commercial details before send. A recipient can fill only fields assigned to their role. Each acceptance refers to an exact presented revision.
- Default proposed verification is SMS. No SMS supplier is selected. SMS requests fail closed until a real adapter is configured; email OTP is a separate, explicitly chosen policy, never a fallback. Email OTP establishes mailbox access, not independent identity or authority.
- No real invitations, provider activation, production migration or cutover during development. Only fictional Hebrew/English documents and isolated mail transports.
- Bearer invitation credentials travel in URL fragments, not request paths/query strings. Explicit CSRF-protected POST exchanges them for a narrowly scoped expiring session. GET/HEAD never accept an invitation, consume a code or sign.
- Public signing uses a standalone response, without Inertia CRM shared props, third-party analytics or Vault content. Completed-copy access is separate from signing authority.
- An application Ed25519 seal supplies integrity evidence, not a signer certificate, Adobe trust or an independent timestamp. Private sealing keys live outside the database; historical public keys and an independently trusted fingerprint are needed for verification.
- No legal-approval subsystem. Demonstration consent is clearly marked as test text. Real templates, verification choice and actual use require business/legal review.

## Phase checklist

- [x] 0: Read request, repository instructions and existing extension contracts; confirm canonical `Noam881/basecrm`; branch from accepted main.
- [x] 0: Prove PDF preservation, Hebrew/mixed scripts, rotation, bounds and dependency licenses.
- [x] 1: Register optional module, additive retained data, state machine and separate permissions.
- [x] 2: Template versions, visual fields, explicit CRM mapping, request preparation and freeze.
- [x] 3: Invitations, outbox, scoped sessions, separate verification policies and limits.
- [x] 4: Sequential individual consent/acceptance, decline and replay protection.
- [x] 5: Durable revisions, retryable finalization, evidence, seals and independent verification.
- [x] 6: Shared workspace/table, client Documents integration, lifecycle operations and notifications.
- [x] 7: Encrypted private artifacts, retention/legal hold, health/recovery tooling and backup rehearsal.
- [x] 8: Synthetic full journey, security/regression checks, mobile/RTL/accessibility review and handoff.

## Missing production inputs

Approved real PDF templates and consent wording; document types and specialist requirements; explicit verification policy for each type; SMS provider/credentials/sender and callback configuration; independently protected sealing-key location and trusted fingerprint distribution; deployment PDF runtime/fonts; storage/backup retention and recovery ownership. Existing Resend mail is reused rather than introducing another email service. No live pilot is approved by a development configuration.

## Installation and operator setup

1. Install the locked `awove/signatures` package with the release, compile the assets, apply additive migrations and run `crm:install` to create missing permission definitions. Add `signatures` to the deployment-controlled installation manifest only when its configuration is ready. Existing installations are not changed by this branch.
2. Grant an active verified staff user a view permission plus the separate actions in the [permission matrix](../packages/awove/signatures/README.md#access). No user or administrator is silently granted these module permissions. Contact/company/Lead access still applies. Templates are installation resources; guest recipients receive no CRM account or grants.
3. Provision the restricted PDF worker described in [dependencies](signatures-dependencies.md). Pin its actual image digest and preflight output. Never expose a privileged Docker socket to PHP. `SIGNATURES_PDF_COMMAND` is a JSON argv array for an operator-controlled isolated wrapper; `SIGNATURES_PDF_SANDBOXED=true` records an assertion that must be verified operationally. Local Python fallback is forbidden in production.
4. Generate the application Ed25519 key with `signatures:keygen` into an existing owner-only directory outside the application. Configure `SIGNATURES_SEAL_KEY_PATH`, `SIGNATURES_SEAL_PUBLIC_FINGERPRINT` and, after rotations, comma-separated `SIGNATURES_SEAL_HISTORICAL_FINGERPRINTS`. Back up private keys separately and distribute trusted public fingerprints independently. No production key is generated by installation or a test.
5. Use existing Resend credentials/sender configuration and HTTPS. Invitation, reminder and copy sends use the existing SDK with provider idempotency keys; logging transports are refused. Configure `SIGNATURES_RESEND_WEBHOOK_SECRET` for the signed `/signatures/webhooks/resend` callback if delivery/bounce reporting is wanted. Without the callback, a successful API result means **provider accepted**, not delivered. The callback is authenticated by the maintained Resend SDK, timestamp bounded and deduplicated.
6. Bind a reviewed real `SmsGateway` implementation when a supplier is selected. Its contract includes an idempotency key and must return an actual acceptance reference or fail. Until then SMS requests cannot send. An email-policy template explicitly chooses mailbox-code verification; the policy is frozen and cannot downgrade after sending.
7. Run the existing scheduler/queue worker. `signatures:maintain --dry-run` reports safe counts; normal maintenance resumes bounded outbox/finalization work, expires pending requests and queues due configured reminders. Disabled modules start none of this activity. Staff retry controls preserve existing signatures.

Sending also checks the actual PDF runtime, key, retention period and signature fields. Specialist-signing and trusted-timestamp interfaces are extension boundaries only; no provider is selected, and templates requiring either service are blocked. No property/brokerage module currently exists in this checkout; Signatures links to shared profiles and the optional Sales opportunity through existing panel contracts. Reserved arbitrary business references fail closed until an owning-module adapter exists.

## Template and request guide

Upload a static supported PDF; choose Hebrew or English, named ordered roles, document type, retention period, consent text/version and an explicit verification policy. The basic placement editor supports text, multiline, dates, checkboxes, signatures and initials. Positions are normalized top-left displayed-page coordinates, including rotated PDFs. Controls remain shared Material 3; field geometry is module layout only. Text that does not fit is rejected rather than truncated. Upload validation and native isolation are not malware scanning; this repository currently has no malware-scanning service.

Create a new immutable version for each template change. Select **Prepare request**, choose an accessible profile, review exact CRM mappings, enter sender values and independently named recipients/capacities. Drafts can be edited before sending, with optimistic version checks. Review the populated preview and explicitly send. Template/CRM changes then have no effect. For corrections, cancel pending signing and prepare a linked replacement; use **Edit draft** to correct its values or recipients. Existing partial signatures remain in the earlier record.

Each recipient explicitly opens their own invitation, requests/enters a short-lived verification code, reviews/downloads the full presented document, fills assigned fields and gives individual consent through **Confirm and sign / אישור וחתימה**. Typed text and normalized vector drawing contain no executable markup or stroke timing. A new recipient is invited only after the prior acceptance is durable and its next revision is available. If generation fails, retry processing; never ask an accepted signer to sign again.

Remind/resend deliberately revokes old invitation links and active recipient sessions and requires fresh verification. It never resets an accepted signature. Invitations last seven days by default, OTPs five minutes, sessions twenty minutes, OTP attempt limit five, resend cooldown sixty seconds and automatic reminder interval forty-eight hours. Configure these independently of legal requirements. Short-lived expired/revoked access requires a fresh staff invitation; the old bearer cannot sign again. Shared email destinations require a distinct supported verification arrangement (for example independently verified distinct SMS numbers); one mailbox-only action cannot serve as two signatures.

Each displayed recipient page also binds every form, PDF and page-image URL to its authenticated signing-session ID. The ID grants no access itself. Opening another invitation in the same browser cannot make an older tab sign, decline or retrieve that other request, even when both PDFs have identical bytes. Validation redirects retain the same context. Route rate limits have separate counter namespaces; page views do not consume the verification-code allowance.

Queued manual reminders retain the requesting staff member and require that member's current reminder permission. Their verification-code deliveries inherit the same authority. Completed-copy recovery similarly retains its actual requesting sender and rechecks both sending and document permissions, including before code delivery. A still-authorized original sender cannot substitute for a requester whose permission was revoked.

## Records, retention and recovery

The original, frozen presentation, each subsequent presentation, final PDF, individual sealed receipts, human-readable evidence, manifest and application seal are retained privately. The server verifies each accepted receipt and its exact referenced document before rendering. Completion requires checked durable artifacts. Downloads return stored bytes. The renderer identity is frozen; changing the engine while a request is pending causes a visible stop until its pinned runtime is restored.

Completed-copy invitations have a separate `copy` purpose and fresh bounded verification. They cannot accept/decline or reopen signing, and show only the agreement rather than other participants' detailed evidence. Staff export requires its own permission and produces a streamed ZIP without a plaintext temporary archive. The completion manifest never changes for later delivery events; the export includes a separately sealed supplement. Obtain the verifier from a trusted source and supply independently trusted public fingerprints, including historical keys. An altered/missing artifact, receipt, manifest or supplement must fail verification.

Retention begins with an accepted signature, including partially signed cancelled/expired records, and completion extends the retained period. Brokerage/exclusivity categories have a minimum seven-year period; other categories use a separately configured period (one-year synthetic default). Legal holds are explicitly audited. This release reports records due for retention review and supplies no automated destructive disposal. Ordinary archival, user/client deletion and module disablement cannot cascade away signed evidence. Raw web/security access-log retention is an operator policy, separate from retained signing evidence; raw codes/tokens/document values are excluded from redirect old-input storage and ordinary module logs.

Recovery requires a consistent database plus encrypted artifact inventory, the historical Laravel decryption keys, external sealing-key backup, public verification keys/fingerprints and pinned renderer. Use `signatures:maintain` or staff retry after transient mail/storage/rendering failures. Ambiguous sends older than Resend's idempotency window require reconciliation rather than blind replay. A protected administrator can recover a completed export while the module is disabled:

```sh
php artisan signatures:export REQUEST_UUID /new/private/export-directory --actor=existing-admin@example.test
php artisan signatures:verify-export /new/private/export-directory --fingerprint=INDEPENDENTLY_TRUSTED_SHA256
```

The output directory must be new and outside public storage; the operator deliberately receives plaintext for offline use. The CLI bypasses only module enablement and still checks active Administrator status, evidence permission and current parent access. No ordinary HTTP bypass exists.

Before reopening a restored installation, keep maintenance mode enabled and workers/scheduler paused. Run `php artisan signatures:invalidate-restored-access --confirm-installation=<exact-installation-id> --actor=<administrator-email>` as described in the [recovery runbook](../packages/awove/signatures/README.md#invalidate-restored-access-before-reopening). It requires a verified active Administrator with Core and Signatures settings permissions, revokes restored guest credentials, suppresses pending delivery secrets and appends an audit event per affected request. It preserves agreement states, acceptances and artifacts and is safe to rerun. Finish inventory/seal verification before resuming activity and issue fresh access through the normal workflow.

After completion, **Resend completed copy** rotates only that recipient's copy invitation/session and requests fresh verification. It requires sending and document permissions and never changes an acceptance, signing status or sealed PDF. If the current private sealing key is unavailable, an already sealed completion package remains recoverable; later operational events are omitted with an explicit export notice until a separately sealed supplement can be produced.

Signing lifetimes and automatic reminders are deployment settings (`SIGNATURES_INVITATION_DAYS`, `SIGNATURES_SESSION_MINUTES`, `SIGNATURES_OTP_MINUTES`, `SIGNATURES_OTP_ATTEMPTS`, `SIGNATURES_OTP_RESEND_SECONDS`, `SIGNATURES_COPY_DAYS`, `SIGNATURES_REMINDERS_ENABLED`, `SIGNATURES_REMINDER_HOURS`). Retention floors are the document-type configuration in `minimum_retention_years`, with a provisional `IL` jurisdiction preset; they are not hardcoded legal rules in Core. Optional explanation records capture an attributed staff assertion with an explicit performed time, channel, language and summary, frozen with the request and retained in evidence. They do not prove that understanding or an explanation occurred.

The [synthetic recovery rehearsal](signatures-recovery-proof.json) restored a genuine completed browser request's database, encrypted inventory and separate key into a fresh isolated database, verified twelve artifacts and both acceptances, rejected a wrong decryption key and a missing referenced file, and revoked restored credentials. Only the rehearsal's own scratch database/destination were removed; the source remained unchanged. This demonstrates the mechanism locally, not the live server's backup configuration. Unreferenced encrypted files from interrupted attempts are retained for deliberate inventory reconciliation rather than unsafe automatic deletion.

## Backend review and release checks

- Confirm installation guards, view/action/parent scopes and recipient signing/copy purpose separation.
- Inspect request/recipient database state guards, immutable records, lock ordering, replay behavior and append-only evidence.
- Confirm no token/code/body enters queue payloads, logs, shared CRM props, third-party analytics or public paths.
- Reconcile uploaded/rendered bytes, Hebrew/mixed scripts, rotation/crop/unit geometry, fonts, bounded parsing and overflow refusal.
- Verify independently pinned current/historical seals and retention/backup restoration, including failed-finalization retries.
- Check real provider configuration and outcomes separately from isolated test adapters; never infer delivery, human reading or legal identity from API acceptance/link access.

Running-cost categories are existing transactional email, the selected SMS provider, private storage/backups and any selected specialist signing or trusted timestamp service. No paid service is activated by this work. Dependency review found no advisory for the newly added ZipStream 3.2.2; the unchanged lock baseline currently reports 29 advisories across Laravel Framework and two existing `spomky-labs` packages. Those existing dependency upgrades require a separate reviewed remediation before production readiness can be claimed.

## Verification record

Final targeted run: **49 tests / 606 assertions passed**, covering all 38 Signatures cases and the 11 localization cases. This includes same-browser, identical-PDF tab isolation; actual requester permission revocation for reminders/copies and their codes; restore-command guards/replays; streamed ZIP integrity; and the actual PDF worker integration. A full earlier repository run passed **1,808 of 1,809** cases; its one failure was the new module overriding the shared Hebrew “In progress” label. That conflict was corrected and the complete localization suite passed in the final batch. The full 52-minute suite was not repeated after that localized correction and the final additions. The separate relevant existing regression batch passed 144 cases / 1,693 assertions. Do not add these overlapping runs together.

Other verified checks: 129 Node tests (including six placement cases); actual restricted Linux PDF rendering and native rendering (eight cases each); nine independent export/tamper checks; five real competing-process/PostgreSQL races; genuine database/ciphertext/key restoration; and two repeated desktop/mobile Hebrew RTL journeys with separate recipient verification, typed/multiple-stroke drawing, final-PDF placement and profile retrieval. The copied Core-only and Signatures-only profiles both built, discovered the expected routes/assets and ran 43 pure unit cases each against an unreachable database endpoint. Those copied-profile checks were not database workflow tests.

TypeScript, Prettier, PHPStan (zero errors), Pint, production assets and deployment-footprint checks passed. Sanitized receipts: [frontend](signatures-frontend-proof.json), [runtime](signatures-runtime-proof.json), [concurrency](signatures-concurrency-proof.json), [recovery](signatures-recovery-proof.json), [independence](signatures-independence-proof.json) and [combined verification](signatures-verification-proof.json). Private fixtures, images, traces, keys and database backups are excluded from Git. New branch CI runs independently; this record reports executed local checks rather than claiming a future CI result.

No production manifest was enabled, no live data was migrated and no real signing invitation or paid provider activation occurred. The demonstrated template and consent are synthetic, with explicitly selected email verification. No real document template is approved for a live pilot. Production activation still requires the concrete inputs above, business/legal review for the actual documents, operational isolation/backup setup and remediation of the unchanged dependency advisories.

## Review references

Read 8 December 2026: [OWASP transaction authorization](https://cheatsheetseries.owasp.org/cheatsheets/Transaction_Authorization_Cheat_Sheet.html), [OWASP logging](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html), [2018 Israeli electronic-signature amendment](https://fs.knesset.gov.il/20/law/20_lsr_491449.pdf), and [published 2024 brokerage ethics regulations](https://www.chamber.org.il/media/169222/tak-11452.pdf). These are implementation references, not a determination of current legal sufficiency. Brokerage-specific documents are separate requests; its retention preset is at least seven years from signing, with explanation recorded only as an asserted, actually performed step. It is not imposed on other installations.
