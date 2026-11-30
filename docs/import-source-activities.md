# Source activity original contracts

This change defines shared exact-original/canonical-identity contracts and an opt-in Core generated source-activity Document adapter. It adds no source fetcher, default policy registration, route, permission or database table. Existing document/history fingerprints and serializers keep their original forms. A server-owned installation policy must explicitly authorize the new source role before use.

## Exact original

`SourceActivityOriginals::from()` accepts exactly `metadata` and `data`. Metadata contains the six original string fields `id`, `event`, `entity`, `user_id`, `created_at`, and `account_id`. Unknown bounded event/entity codes remain unchanged. The source author may be a system ID such as `-4`; it is not the native ingestion actor. `created_at` remains the exact 17-digit source string, separate from native ingestion time. The contract does not invent an ISO timestamp or backdate a CRM action.

`data` is a nonnull UTF-8 string bounded to 1MiB. It may be empty, whitespace, non-JSON text, JSON containing large numeric lexemes, escaped text, or the literal string `null`. The contract does not trim, parse, render, normalize or reconstruct it. Embedded NUL is preserved as part of the string; a later storage adapter must use a lossless safe representation and its own native limits. A string's interpreted subset is never a replacement for the complete original.

`metadata()` is metadata-only. `data()` and `original()` are explicit raw access for a protected writer/reader after its authority checks. JSON serialization returns metadata only; debug output redacts data, the raw holder is opaque to `var_export`, and implicit PHP serialization is refused. These are safeguards against accidental exposure, not authorization or protection against arbitrary trusted PHP/reflection. Never put explicit raw exports in generic model serialization, activity details, initial Inertia props, queues or logs.

## Canonical identity

`SourceActivityIdentity::from()` accepts exactly `boundary`, `provider`, `source_account`, `board_id`, `event_id`, and `revision`. Identifiers are opaque strings and preserve case and leading zeroes; they are never coerced from numbers. A revision is an integer from 1 through 1,000,000.

`family()` returns the fixed ordered five-part event identity, excluding revision. `versioned()` adds the reviewed revision. Matched Item IDs, windows, releases, owners, placement and request UUIDs are deliberately absent. All provider-filter matches therefore refer to the same event family rather than defining separate events. The contracts do not themselves claim, lock, deduplicate or verify source/native state. `SourceActivityLedger` binds this tuple to a metadata-only cross-owner check and the existing atomic Ledger mapping/reservation. All modules must use `entity_type=activity-event`, `target_role=source-activity`, and `relation_key=canonical`; the destination type may differ. The guard refuses another custodian before loading any retained raw artifact. Changed original data, membership evidence or placement requires conflict/review or a separately reviewed revision; it cannot masquerade as an unchanged replay.

`SourceActivityOriginals::assertIdentity()` binds the original account/event fields to this identity. The actual board, provider, verified source context, runtime boundary and every native Gate still belong to the server-owned source policy. A syntactically valid identity is not proof of an actual source board or authorization to retain anything.

`SourceActivityEvidence` keeps observed provider-filter memberships and independently interpreted references separate. A filter match does not prove exclusive ownership, and an unresolved reference is not permission to fetch another Item or guess a client. No first-match selection or per-member artifact cloning is permitted.

## Retention and review custody

Business ownership and protected review custody are separate. A reviewed policy may allow the module owning a known changed column to retain the uninterpreted complete original in restricted import review while whole-envelope ownership stays `Unknown`. Ordinary unresolved Core events may use a verified internal Company review context selected by installation policy, consistent with protected source-document review. No installation-specific Company ID belongs in these shared contracts.

This is not a fallback from known mixed or Marketing ownership into ordinary Core activity. **Marketing module** originals remain behind Marketing authority. Financial originals remain behind Finance authority and all associated identity Gates. Credential signals or an explicit Vault board require the actual normal Vault Request/ImportWindow; this contract does not create a grant or authorize CLI access to Vault originals. Unresolved sensitive custody remains pending protected review.

The Core adapter reuses current storage; the other module adapters remain separate work:

- Core currently supports only revision 1 in an approved internal Company/actual Board import-review context. `importSourceActivity()` requires `SourceActivitySourcePolicy`, retains a genuine `generated-source-activity` Document through the existing durable private journal/encrypted intake, and verifies all referenced mappings and current identity Gates before and after the raw policy. Generic metadata exposes bounded codes, exact timestamp ticks, flags and counts; complete originals/evidence are available only in the protected export.
- Finance: a dedicated activity-event API using the existing `reference` Record and a provenance facts Entry, never a fake Item, charge, payment or Source column.
- Marketing: a dedicated typed immutable History entry with a genuine verified context, independent of attribution/canonical fields.
- Vault: a real Request/ImportWindow-only encrypted Note with atomic Ledger/create/decrypt-readback/finish and its own protected source-history reader.

No additional event tables or generic integration pipeline is required by these contracts. Do not broaden `LegacyPayload`, `OriginalFields`, ordinary comments or canonical business writers to disguise an event. New adapters must preserve the entire exact string, source metadata, all membership evidence and existing module-specific size/ACL limits. The Core export contains a fixed provenance header and a JSON envelope; its `originals.data` value round-trips the exact original string, including NUL and non-JSON text. Native generated exports are bounded to 3MiB. An otherwise valid 1MiB original whose escaped complete export exceeds that bound is refused before a journal or native write; it is never truncated. All original metadata, complete membership evidence, custody and current referenced identity associations bind the source fingerprint. Changed revision-1 evidence conflicts rather than creating a second artifact.

Core review reads require fresh `imports.manage`, global Lead/Identity visibility, the Sales capability and all associated identity Gates. The existing document stream rechecks these immediately before sending bytes. A revoked permission cannot leave a previously constructed stream readable. Core review is deliberately broader-access only: unresolved membership is not converted into a guessed client association.

## Validation

Pure tests exercise exact opaque string fidelity, metadata precision/types, canonical identity separation, typed evidence, immutable copies, accidental serialization redaction and fixed errors. Native durability tests use fictional records in an isolated local test schema and cover complete original readback, replay/conflict, another custodian, export limits, changed references, late permission revocation and lost acknowledgments. No source provider or live target is used by these tests.
