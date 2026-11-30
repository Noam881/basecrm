import assert from "node:assert/strict";
import test from "node:test";
import {
    sourceImportFailure,
    importFailureLabel,
    retainedImportKey,
} from "../../packages/awove/vault/resources/js/import-state.ts";

test("only exact bounded source-error metadata is accepted for its corresponding status", () => {
    for (const category of [
        "network_error",
        "http_error",
        "authentication_failed",
        "access_denied",
        "api_error",
        "version_mismatch",
        "invalid_response",
        "response_too_large",
    ]) {
        assert.deepEqual(
            sourceImportFailure(502, { phase: "source_query", category }),
            { phase: "source_query", category },
        );
    }
    assert.deepEqual(
        sourceImportFailure(429, {
            phase: "source_query",
            category: "rate_limited",
        }),
        { phase: "source_query", category: "rate_limited" },
    );
    for (const category of ["source_mismatch", "prohibited_data"])
        assert.deepEqual(
            sourceImportFailure(422, { phase: "source_validation", category }),
            { phase: "source_validation", category },
        );
    for (const status of [401, 403, 404, 419, 423, 503])
        assert.equal(
            sourceImportFailure(status, {
                phase: "source_query",
                category: "network_error",
            }),
            undefined,
        );
    for (const value of [
        null,
        [],
        "network_error",
        { phase: "source_query", category: "unapproved" },
        {
            phase: "source_query",
            category: "network_error",
            message: "Fictional upstream diagnostic",
        },
        { phase: "source_validation", category: "network_error" },
    ])
        assert.equal(sourceImportFailure(502, value), undefined);
});

test("source connection, validation and rate errors yield fixed safe actions without upstream text", () => {
    assert.match(
        importFailureLabel(
            { phase: "source_query", category: "access_denied" },
            502,
        ),
        /source connection needs operator review/,
    );
    assert.match(
        importFailureLabel(
            { phase: "source_validation", category: "source_mismatch" },
            422,
        ),
        /source record needs operator review/,
    );
    assert.match(
        importFailureLabel(
            { phase: "source_query", category: "rate_limited" },
            429,
        ),
        /Wait before retrying/,
    );
    assert.match(
        importFailureLabel(
            { phase: "source_query", category: "version_mismatch" },
            502,
        ),
        /API version needs operator review/,
    );
    assert.equal(
        importFailureLabel(undefined, 502),
        "The source import could not be completed. Retry the retained request after reviewing the issue.",
    );
    assert.equal(
        importFailureLabel(undefined, 0),
        importFailureLabel(undefined, 502),
    );
});

test("null progress cannot erase an ambiguous UUID and a valid authoritative pending UUID is explicit", () => {
    const a = "11111111-1111-4111-8111-111111111111";
    const b = "22222222-2222-4222-8222-222222222222";
    assert.deepEqual(retainedImportKey(a, null), {
        key: a,
        restoredDifferent: false,
    });
    assert.deepEqual(retainedImportKey(a, a), {
        key: a,
        restoredDifferent: false,
    });
    assert.deepEqual(retainedImportKey(null, b), {
        key: b,
        restoredDifferent: false,
    });
    assert.deepEqual(retainedImportKey(a, b), {
        key: b,
        restoredDifferent: true,
    });
    assert.deepEqual(retainedImportKey(null, null), {
        key: null,
        restoredDifferent: false,
    });
    for (const key of [undefined, {}, "unapproved", "Fictional diagnostic"])
        assert.throws(
            () => retainedImportKey(a, key),
            /Invalid import progress/,
        );
});
