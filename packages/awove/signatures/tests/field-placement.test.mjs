import { strict as assert } from "node:assert";
import { test } from "node:test";
import {
    fieldProblems,
    moveField,
    newField,
    placement,
} from "../resources/js/fields.ts";

const original = () =>
    newField(
        "signature",
        "signature_one",
        1,
        0.2,
        0.7,
        "client",
        "Client signature",
    );

test("new fields fit the bottom-right of a document without changing page or recipient ownership", () => {
    for (const type of [
        "text",
        "multiline",
        "date",
        "checkbox",
        "signature",
        "initials",
    ]) {
        const field = newField(
            type,
            "field_one",
            2,
            0.999,
            0.999,
            "client",
            "Fictional field",
        );
        assert.ok(
            field.x >= 0 &&
                field.y >= 0 &&
                field.x + field.width <= 1 &&
                field.y + field.height <= 1,
        );
        assert.equal(field.page, 2);
        assert.equal(
            field.source,
            ["signature", "initials"].includes(type) ? "recipient" : "sender",
        );
        assert.equal(
            field.role,
            ["signature", "initials"].includes(type) ? "client" : null,
        );
    }
});
test("display coordinates remain physical left/top in RTL and moves do not mutate a frozen source", () => {
    const source = Object.freeze(original());
    const moved = moveField(source, -0.05, 0.02);
    assert.equal(moved.x, 0.2 - 0.05);
    assert.equal(moved.y, 0.7 + 0.02);
    assert.equal(moved.role, "client");
    assert.equal(source.x, 0.2);
    assert.equal(source.y, 0.7);
});
test("invalid coordinates, undersized controls and font sizes are normalized to the server schema", () => {
    const field = placement({
        ...original(),
        x: Infinity,
        y: -4,
        width: NaN,
        height: -2,
        font_size: 39.7,
    });
    assert.deepEqual(
        [field.x, field.y, field.width, field.height, field.font_size],
        [0, 0, 0.02, 0.01, 32],
    );
    assert.deepEqual(fieldProblems([field], ["client"], [1]), []);
    const moved = moveField(original(), NaN, Infinity);
    assert.deepEqual([moved.x, moved.y], [0.2, 0.7]);
});
test("field validation blocks unavailable pages, duplicate keys and missing recipient roles", () => {
    const a = original();
    const issues = fieldProblems(
        [a, { ...a, page: 3, role: "unknown" }],
        ["client"],
        [1, 2],
    );
    assert.equal(issues.length, 3);
    assert.ok(issues.some((issue) => issue.includes("unique")));
    assert.ok(
        issues.some((issue) => issue.includes("available document page")),
    );
    assert.ok(issues.some((issue) => issue.includes("available role")));
});
test("recipient confirmation fields are allowed but signatures cannot be sender-controlled", () => {
    for (const type of ["text", "multiline", "date", "checkbox"]) {
        assert.deepEqual(
            fieldProblems([{ ...original(), type }], ["client"], [1]),
            [],
        );
    }
    assert.ok(
        fieldProblems(
            [{ ...original(), source: "sender", role: null }],
            ["client"],
            [1],
        ).some((issue) => issue.includes("completed by a recipient")),
    );
});
test("out-of-page fields, invalid font sizes and oversized field collections cannot be saved", () => {
    assert.ok(
        fieldProblems(
            [{ ...original(), x: 0.99, font_size: 8.5 }],
            ["client"],
            [1],
        ).some((issue) => issue.includes("whole-number")),
    );
    assert.ok(
        fieldProblems([{ ...original(), x: 0.99 }], ["client"], [1]).some(
            (issue) => issue.includes("inside"),
        ),
    );
    const fields = Array.from({ length: 81 }, (_, i) => ({
        ...original(),
        key: `field_${i}`,
    }));
    assert.deepEqual(fieldProblems(fields, ["client"], [1]), [
        "A document can contain up to 80 fields.",
    ]);
});
