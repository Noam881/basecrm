// Actual shared downloader, fictional fetch/DOM only; no browser, provider, environment or database.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
const root = fileURLToPath(new URL("../..", import.meta.url));

test("protected source-history downloads require the current grant and an active view", async (t) => {
    const envDir = mkdtempSync(path.join(tmpdir(), "vault-review-unit-"));
    const oldDocument = globalThis.document;
    const oldFetch = globalThis.fetch;
    const createURL = URL.createObjectURL;
    const revokeURL = URL.revokeObjectURL;
    let clicked = 0;
    let created = 0;
    let revoked = 0;
    globalThis.document = {
        documentElement: { lang: "en", dataset: {} },
        cookie: "",
        querySelectorAll: () => [],
        createElement: () => ({ click: () => clicked++, remove() {} }),
    };
    URL.createObjectURL = (blob) => {
        assert.ok(blob instanceof Blob);
        created++;
        return "blob:fictional-review";
    };
    URL.revokeObjectURL = (value) => {
        assert.equal(value, "blob:fictional-review");
        revoked++;
    };
    const server = await createServer({
        root,
        envDir,
        configFile: false,
        resolve: { alias: { "@": path.join(root, "resources/js") } },
        server: { middlewareMode: true, hmr: false, ws: false },
        optimizeDeps: { noDiscovery: true },
    });
    const security = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/security.ts",
    );
    t.after(async () => {
        security.clearSensitive(true);
        globalThis.document = oldDocument;
        globalThis.fetch = oldFetch;
        URL.createObjectURL = createURL;
        URL.revokeObjectURL = revokeURL;
        await server.close();
        rmSync(envDir, { recursive: true, force: true });
    });
    let index = 0;
    const grant = () => {
        const issued = Date.now() + ++index;
        security.adoptStatus({
            enrolled: true,
            approved: true,
            unlocked: true,
            issued_at: new Date(issued).toISOString(),
            expires_at: new Date(issued + 300000).toISOString(),
            server_now: new Date(issued).toISOString(),
            step: "email_start",
            challenge_id: null,
            dev_question_mode: false,
            question: null,
            can_admin: true,
        });
    };
    const response = () =>
        new Response('{"data":"FICTIONAL-ONLY\\u0000"}', {
            status: 200,
            headers: {
                "Content-Disposition":
                    'attachment; filename="protected-source-activity.json"',
            },
        });

    await t.test(
        "locked downloads never fetch or create a blob URL",
        async () => {
            security.clearSensitive(true);
            globalThis.fetch = async () =>
                assert.fail("locked fetch must not run");
            await assert.rejects(
                security.downloadSourceEvent(8),
                (error) => error.code === 423,
            );
            assert.equal(created, 0);
        },
    );
    await t.test(
        "a delayed response after lock releases no download",
        async () => {
            grant();
            let release;
            globalThis.fetch = async () =>
                new Promise((resolve) => {
                    release = resolve;
                });
            const pending = security.downloadSourceEvent(8);
            security.clearSensitive(true);
            release(response());
            await assert.rejects(pending, (error) => error.code === 423);
            assert.equal(created, 0);
            assert.equal(clicked, 0);
        },
    );
    await t.test(
        "a closed review view refuses even a successful current response",
        async () => {
            grant();
            globalThis.fetch = async () => response();
            await assert.rejects(
                security.downloadSourceEvent(8, () => false),
                (error) => error.code === 423,
            );
            assert.equal(created, 0);
        },
    );
    await t.test(
        "an explicit current download sends only the canonical selector and revokes its URL",
        async () => {
            grant();
            let calls = 0;
            globalThis.fetch = async (url, options) => {
                calls++;
                assert.equal(url, "/vault/api/source-history/8/export");
                assert.equal(options.method, "POST");
                assert.equal(options.body, undefined);
                assert.equal(options.cache, "no-store");
                assert.equal(options.credentials, "same-origin");
                return response();
            };
            await security.downloadSourceEvent(8);
            assert.equal(calls, 1);
            assert.equal(created, 1);
            assert.equal(clicked, 1);
            assert.equal(revoked, 1);
        },
    );
});
