# Source activity original contracts

This change provides two pure contracts only. It adds no source fetcher, importer, policy registration, route, permission, database table, native write or user-facing activity. Existing document/history fingerprints and serializers are unchanged.

## Exact original

`SourceActivityOriginals::from()` accepts exactly `metadata` and `data`. Metadata contains the six original string fields `id`, `event`, `entity`, `user_id`, `created_at`, and `account_id`. Unknown bounded event/entity codes remain unchanged. The source author may be a system ID such as `-4`; it is not the native ingestion actor. `created_at` remains the exact 17-digit source string, separate from native ingestion time. The contract does not invent an ISO timestamp or backdate a CRM action.

`data` is a nonnull UTF-8 string bounded to 1MiB. It may be empty, whitespace, non-JSON text, JSON containing large numeric lexemes, escaped text, or the literal string `null`. The contract does not trim, parse, render, normalize or reconstruct it. Embedded NUL is preserved as part of the string; a later storage adapter must use a lossless safe representation and its own native limits. A string's interpreted subset is never a replacement for the complete original.

`metadata()` is metadata-only. `data()` and `original()` are explicit raw access for a protected writer/reader after its authority checks. JSON serialization returns metadata only; debug output redacts data, the raw holder is opaque to `var_export`, and implicit PHP serialization is refused. These are safeguards against accidental exposure, not authorization or protection against arbitrary trusted PHP/reflection. Never put explicit raw exports in generic model serialization, activity details, initial Inertia props, queues or logs.

## Canonical identity

`SourceActivityIdentity::from()` accepts exactly `boundary`, `provider`, `source_account`, `board_id`, `event_id`, and `revision`. Identifiers are opaque strings and preserve case and leading zeroes; they are never coerced from numbers. A revision is an integer from 1 through 1,000,000.

`family()` returns the fixed ordered five-part event identity, excluding revision. `versioned()` adds the reviewed revision. Matched Item IDs, windows, releases, owners, placement and request UUIDs are deliberately absent. All provider-filter matches therefore refer to the same event family rather than defining separate events. The contracts do not themselves claim, lock, deduplicate or verify source/native state. A future native service must bind this tuple to a metadata-only cross-owner Ledger check and atomic family lock before claiming one canonical artifact. Changed original data, membership evidence or placement requires conflict/review or a separately reviewed revision; it cannot masquerade as an unchanged replay.

`SourceActivityOriginals::assertIdentity()` binds the original account/event fields to this identity. The actual board, provider, verified source context, runtime boundary and every native Gate still belong to the server-owned source policy. A syntactically valid identity is not proof of an actual source board or authorization to retain anything.

Observed provider-filter memberships and independently interpreted references remain separate evidence supplied by future typed policies. A filter match does not prove exclusive ownership, and an unresolved reference is not permission to fetch another Item or guess a client. No first-match selection or per-member artifact cloning is permitted.

## Retention and review custody

Business ownership and protected review custody are separate. A reviewed policy may allow the module owning a known changed column to retain the uninterpreted complete original in restricted import review while whole-envelope ownership stays `Unknown`. Ordinary unresolved Core events may use a verified internal Company review context selected by installation policy, consistent with protected source-document review. No installation-specific Company ID belongs in these shared contracts.

This is not a fallback from known mixed or Marketing ownership into ordinary Core activity. **Marketing module** originals remain behind Marketing authority. Financial originals remain behind Finance authority and all associated identity Gates. Credential signals or an explicit Vault board require the actual normal Vault Request/ImportWindow; this contract does not create a grant or authorize CLI access to Vault originals. Unresolved sensitive custody remains pending protected review.

The smallest later native implementation reuses current storage:

- Confirmed Core or approved ordinary review custody: a genuine generated source-activity Document through the durable private journal/storage/intake path, with a typed `activity-event` source policy and protected detail/export.
- Finance: a dedicated activity-event API using the existing `reference` Record and a provenance facts Entry, never a fake Item, charge, payment or Source column.
- Marketing: a dedicated typed immutable History entry with a genuine verified context, independent of attribution/canonical fields.
- Vault: a real Request/ImportWindow-only encrypted Note with atomic Ledger/create/decrypt-readback/finish and its own protected source-history reader.

No additional event tables or generic integration pipeline is required by these contracts. Do not broaden `LegacyPayload`, `OriginalFields`, ordinary comments or canonical business writers to disguise an event. New adapters must preserve the entire exact string, source metadata, all membership evidence and existing module-specific size/ACL limits. Native durable readback, replay/conflict/lost-ack behavior, late authority checks, and unchanged old golden fingerprints remain required before activation. None is claimed by this contract-only change.

## Validation

The unit tests are pure: no application/environment bootstrap, source request, SQL, PDO, filesystem storage or native mutation. They exercise opaque string fidelity, metadata precision/types, bounded validation, canonical identity separation, immutable copies, accidental serialization redaction and fixed errors. Native retention/ACL/concurrency behavior is intentionally deferred to the separately reviewed adapters.
