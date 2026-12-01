# Protected source activity selectors

The optional Vault activity importer uses an immutable deployment-controlled catalog and a real human Request with the existing fixed 300-second unlock. A selector locates a frozen provider page; it never grants ownership of its opaque original or chooses a client. Unknown whole ownership stays in protected review custody. No Source body is read by a CLI, queue or background task.

Catalog version 1 retains its exact Item-filter shape and behavior. Version 2 adds an explicit `selector_kind` and `selector_evidence` to every shard:

- `item`: requires the real nonnull `item_id`, null selector evidence and the existing actual provider membership. It uses the unchanged fixed Item-filter query.
- `board`: requires `item_id: null` and exact census evidence containing `kind: board-census`, the reviewed metadata report SHA256 and a SHA256 of the ordered complete six-field metadata list. It uses a fixed Board query that omits `item_ids` entirely. A Board ID, zero, arbitrary Item or empty Item-filter array cannot stand in for a missing membership.

Both kinds require the real verified account/internal Company and Board context, exact account/API/window/page/limit, full expected metadata and two identical complete opaque-string reads. The existing 45-second start reserve, 20-second transport budget, 1MiB response bound, maximum 100 new Notes per Request and all current/late Gates remain unchanged. Census evidence is metadata provenance in the immutable catalog/batch revision; it is not a fabricated provider match or interpreted payload reference.

A Board event without a selected-item match has empty provider memberships and interpreted references, plus an explicit `board_observed_no_selected_item_match` flag. This proves neither irrelevance nor a business owner. It creates no Item, Lead, Contact, client association or ordinary CRM activity. Known matched events repeated on a Board page retain the exact existing context and canonical UUID. Their actual retained originals must agree with the new complete reads before any pending event is written; changed overlaps block the pending originals without rewriting accepted receipts.

Prepare a new combined catalog before activation. Do not silently rebind an armed or accepted catalog. Existing v1 serialization, canonical identities, Note fingerprints, protected review/download APIs and metadata-only frontier remain compatible. All native claims/create/decrypt-readback/finish operations retain their existing atomic behavior. A later supplement to accepted scope requires separately reviewed batch/context and canonical receipt lineage.

An observed metadata census is not all-time completeness, payload ownership or native retention. Unknown older Board-wide coverage, later source changes, prohibited originals, size refusals and drift remain explicit pending boundaries. No new schema, permission, default policy or automatic activation is added by selector support.
