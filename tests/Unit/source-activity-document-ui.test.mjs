// Pure DTO acceptance only: no Vue mounting, environment, browser, network or backend.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { stripTypeScriptTypes } from "node:module";
import test from "node:test";
import { runInNewContext } from "node:vm";

const component = readFileSync(
    new URL(
        "../../packages/awove/crm-core/resources/js/components/IdentityDocuments.vue",
        import.meta.url,
    ),
    "utf8",
);
const begin = component.indexOf("function validSource(");
const end = component.indexOf("\nasync function loadDocuments()", begin);
assert.ok(begin >= 0 && end > begin);
const validSource = runInNewContext(
    `${stripTypeScriptTypes(component.slice(begin, end))}\nvalidSource`,
);
const activity = () => ({
    author: { name: null, source_id: "-4" },
    source_created_at: null,
    source_updated_at: null,
    kind: "generated-source-activity",
    context: null,
    board_id: "000board-fixture",
    source_id: "000event-fixture",
    event_code: "Future_Code-1",
    entity_code: "FutureEntity",
    source_timestamp_ticks: "20260102030405006",
    access_scope: "import-review",
    review_flags: ["source_activity_review_required"],
    provider_match_count: 0,
    unresolved_reference_count: 0,
});

test("protected activity metadata accepts exact opaque IDs, unknown codes and counter boundaries", () => {
    assert.equal(validSource(activity()), true);
    assert.equal(
        validSource({
            ...activity(),
            provider_match_count: 1581,
            unresolved_reference_count: 3162,
        }),
        true,
    );
    assert.equal(
        validSource({ ...activity(), event_code: `Z${"a".repeat(127)}` }),
        true,
    );
});

test("every existing source kind and valid legacy context retain their previous acceptance", () => {
    assert.equal(validSource(null), true);
    assert.equal(validSource(undefined), true);
    const base = {
        author: { name: null },
        source_created_at: null,
        source_updated_at: null,
        context: null,
    };
    for (const kind of [
        "file-column",
        "item-assets-all",
        "update",
        "reply",
        "generated-reference",
        "generated-history",
    ]) {
        assert.equal(validSource({ ...base, kind }), true, kind);
    }
    assert.equal(
        validSource({
            ...base,
            kind: "update",
            context: {
                kind: "update",
                lead_id: 7,
                activity_id: 9,
                url: "/leads/7",
            },
        }),
        true,
    );
    for (const access_scope of ["profile", "import-review"]) {
        assert.equal(
            validSource({
                ...base,
                kind: "generated-document",
                access_scope,
                source_kind: "workdoc",
                source_id: "doc-fixture",
                review_flags: [],
            }),
            true,
        );
    }
    for (const kind of [
        "generated-board-discussion",
        "board-discussion-attachment",
    ]) {
        assert.equal(
            validSource({
                ...base,
                kind,
                access_scope: "import-review",
                board_id: "board-fixture",
                post_id: "post-fixture",
                reply_id: null,
                review_flags: ["source_board_discussion_purpose_unresolved"],
            }),
            true,
        );
    }
});

test("activity metadata refuses profile access, native context links, raw expansions and extra source attribution", () => {
    for (const [key, value] of [
        ["access_scope", "profile"],
        [
            "context",
            { kind: "update", lead_id: 7, activity_id: 9, url: "/leads/7" },
        ],
        ["source_created_at", "2026-01-02T03:04:05Z"],
        ["source_updated_at", "2026-01-02T03:04:05Z"],
        ["data", "FICTIONAL_RAW_SENTINEL"],
        ["evidence", { provider_matches: [] }],
        ["url", "https://fictional.invalid"],
        ["item_id", "invented-member"],
        ["author", { name: "Fictional name", source_id: "-4" }],
        ["author", { name: null }],
        [
            "author",
            { name: null, source_id: "-4", url: "https://fictional.invalid" },
        ],
    ])
        assert.equal(validSource({ ...activity(), [key]: value }), false, key);
});

test("activity metadata refuses coercion, malformed bounded metadata, review flags and counters", () => {
    for (const [key, values] of Object.entries({
        board_id: [12, "", "board fixture", "board\n", "b".repeat(256)],
        source_id: [12, null, "event/fixture", "event\n"],
        event_code: [12, "", "1code", "a".repeat(129), "event\n"],
        entity_code: [null, "has space", "event\n"],
        source_timestamp_ticks: [
            20260102030405006,
            "2026010203040500",
            "202601020304050060",
            "20260102030405006\n",
            "2026-01-02T00:00Z",
        ],
        review_flags: [
            [],
            ["other"],
            [
                "source_activity_review_required",
                "source_activity_review_required",
            ],
            ["source_activity_review_required", 12],
            ["source_activity_review_required", "flag\n"],
            ["source_activity_review_required", "a".repeat(65)],
            [
                "source_activity_review_required",
                ...Array.from({ length: 20 }, (_, i) => `flag-${i}`),
            ],
        ],
        provider_match_count: [-1, 1582, 1.5, "1", true, null],
        unresolved_reference_count: [-1, 3163, 1.5, "1", true, null],
    }))
        for (const value of values)
            assert.equal(
                validSource({ ...activity(), [key]: value }),
                false,
                key,
            );
    for (const key of Object.keys(activity())) {
        const source = activity();
        delete source[key];
        assert.equal(validSource(source), false, `missing ${key}`);
    }
    for (const source_id of [12, null, "-4\n", "", "has space"]) {
        assert.equal(
            validSource({ ...activity(), author: { name: null, source_id } }),
            false,
            "author ID",
        );
    }
});

test("activity labels use localized shared notices without displaying or converting opaque ticks", () => {
    const messages = JSON.parse(
        readFileSync(
            new URL(
                "../../packages/awove/crm-core/resources/lang/he.json",
                import.meta.url,
            ),
            "utf8",
        ),
    );
    for (const key of [
        "Source activity original",
        "Source activity requires review",
    ])
        assert.match(messages[key], /[\u0590-\u05ff]/u);
    const template = component.slice(component.indexOf("<template>"));
    assert.match(template, /t\("Source activity original"\)/);
    assert.match(
        template,
        /class="crm-notice-panel"[\s\S]*?reviewLabel\("source_activity_review_required"\)/,
    );
    assert.doesNotMatch(
        template,
        /source_timestamp_ticks|event_code|entity_code|provider_match_count|unresolved_reference_count/,
    );
});
