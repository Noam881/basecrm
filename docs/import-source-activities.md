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

## Shared review storage

`SourceActivityEnvelope` provides canonical base64 storage for the exact UTF-8 scalar where JSONB cannot retain embedded NUL. The encoding is reversible, not encryption. Decoding requires the exact schema, strict canonical base64, the original byte bound and the same original metadata contract. `json()` sorts object keys with string semantics for JSONB-stable fingerprints; lists and the original scalar remain unchanged.

`SourceActivityReviewContext` keeps review custody distinct from `whole_owner` (`unknown`, `core`, `finance`, `marketing`, `vault`, or `mixed`). It validates a revision-1 role, mandatory review flag, exact metadata and complete typed evidence. `verify()` proves an account/internal Company and genuine Board mapping to that Company, every retained reference receipt, and current Core Gates for all mapped Leads/contacts/companies and their live associations. It returns metadata facts for each module's fingerprint. It does not grant module access, choose a customer from membership or approve raw purpose. Each module supplies those decisions through an explicitly registered policy.

## Finance adapter

`Finance\History\SourceEvents::preserve()` takes the actor, runtime boundary/batch, verified internal Company and Board mapping IDs, request UUID, typed review context and complete originals. It atomically retains one existing `reference` Record in protected unresolved review and one provenance `facts` Entry. This is a genuine source-event envelope, not an invented source Item/column, financial charge, invoice or payment. Native ingestion time stays separate from the exact source author/timestamp strings. All provider memberships remain in one artifact.

Finance has an empty-by-default `SourceEventSources` registry. Its policy must approve the actual account/Board/context and the whole raw original; only Finance or unknown whole ownership is eligible for this ordinary Finance custody. Known Marketing, Vault or mixed custody cannot silently fall back here. Reads require fresh Finance history authority, import-review authority, global Core review access, complete reference Gates and verified source/target fingerprints. Generic financial history tables, counts, detail/entry and file paths exclude these canonical event records. The explicit `entry()` service and `/finance/history/source-events/{record}/export` route are the protected original readers; delayed exports rerun the complete reader before their first byte. Ordinary identity viewers receive no event data.

The shared canonical Ledger identity is identical to Core's; another custodian is refused before a retained payload is selected. Same-request verified replay uses its original receipt and current native readback without rewriting the original observed fingerprint. A new request can replay an unchanged canonical artifact; changed original data, references, custody or placement must conflict or receive separately reviewed future revision support. Late permission/reference changes, expired reservations and caller-owned transactions fail closed. No Finance policy is registered or real migration executed by this code change.
