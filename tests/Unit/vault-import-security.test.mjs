// Native Node/Vite module tests only: no browser, provider, database or real environment files.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
import "vue";

const root = fileURLToPath(new URL("../..", import.meta.url));

test("actual Vault request security distinguishes source failures while retaining fixed-window fail-closed guards", async (t) => {
    const emptyEnv = mkdtempSync(path.join(tmpdir(), "vault-unit-env-"));
    const oldDocument = globalThis.document;
    const oldFetch = globalThis.fetch;
    const oldNow = Object.getOwnPropertyDescriptor(performance, "now");
    globalThis.document = {
        documentElement: { lang: "en", dataset: {} },
        cookie: "",
        querySelectorAll: () => [],
    };
    const server = await createServer({
        root,
        envDir: emptyEnv,
        configFile: false,
        resolve: { alias: { "@": path.join(root, "resources/js") } },
        server: { middlewareMode: true, hmr: false, ws: false },
        optimizeDeps: { noDiscovery: true },
    });
    let security;
    t.after(async () => {
        security?.clearSensitive(true);
        if (oldNow) Object.defineProperty(performance, "now", oldNow);
        else delete performance.now;
        globalThis.document = oldDocument;
        globalThis.fetch = oldFetch;
        await server.close();
        rmSync(emptyEnv, { recursive: true, force: true });
    });
    security = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/security.ts",
    );
    let elapsed = 0;
    let grantIndex = 0;
    Object.defineProperty(performance, "now", {
        configurable: true,
        value: () => elapsed,
    });
    const grant = () => {
        elapsed = 0;
        const issued = Date.UTC(2026, 0, 1) + ++grantIndex * 1000;
        const status = {
            auth_mode: "email_riddle",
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
        };
        security.adoptStatus(status);
        assert.equal(security.isUnlocked(), true);
        return status;
    };
    const response = (status, value) =>
        new Response(JSON.stringify(value), {
            status,
            headers: { "Content-Type": "application/json" },
        });

    await t.test(
        "502/422/429 retain the original grant and expose only bounded source metadata without retries",
        async () => {
            for (const [code, phase, category] of [
                [502, "source_query", "network_error"],
                [422, "source_validation", "source_mismatch"],
                [429, "source_query", "rate_limited"],
            ]) {
                grant();
                const generation = security.securityGeneration();
                let calls = 0;
                globalThis.fetch = async (url) => {
                    assert.equal(url, "/vault/api/imports/monday/next");
                    calls++;
                    return response(code, {
                        message: "Fictional upstream detail",
                        import_error: { phase, category },
                    });
                };
                await assert.rejects(
                    security.request(
                        "/vault/api/imports/monday/next",
                        "POST",
                        { request_key: "11111111-1111-4111-8111-111111111111" },
                        true,
                    ),
                    (error) => {
                        assert.equal(error.code, code);
                        assert.deepEqual(error.importFailure, {
                            phase,
                            category,
                        });
                        return true;
                    },
                );
                assert.equal(calls, 1);
                assert.equal(security.isUnlocked(), true);
                assert.equal(security.currentGeneration(generation), true);
            }
        },
    );

    await t.test(
        "an unreadable successful acknowledgement does not retry or replace the grant",
        async () => {
            grant();
            const generation = security.securityGeneration();
            let calls = 0;
            globalThis.fetch = async () => {
                calls++;
                return new Response("{", {
                    status: 200,
                    headers: { "Content-Type": "application/json" },
                });
            };
            await assert.rejects(
                security.request(
                    "/vault/api/imports/monday/next",
                    "POST",
                    {},
                    true,
                ),
                SyntaxError,
            );
            assert.equal(calls, 1);
            assert.equal(security.currentGeneration(generation), true);
        },
    );

    await t.test(
        "status refresh cannot extend the fixed 300-second deadline after a source failure",
        async () => {
            const status = grant();
            let calls = 0;
            globalThis.fetch = async (url) => {
                calls++;
                assert.equal(url, "/vault/api/auth/status");
                return response(200, status);
            };
            elapsed = 200000;
            await security.refreshStatus();
            elapsed = 300001;
            await assert.rejects(
                security.request(
                    "/vault/api/imports/monday/next",
                    "POST",
                    {},
                    true,
                ),
                (error) => error.code === 423,
            );
            assert.equal(
                calls,
                1,
                "expired sensitive request is rejected before fetch",
            );
            assert.equal(security.isUnlocked(), false);
        },
    );

    await t.test(
        "auth/readiness failures lock, clear the generation and cannot be revived by polling the same grant",
        async () => {
            for (const code of [401, 403, 404, 419, 423, 503]) {
                const status = grant();
                const generation = security.securityGeneration();
                globalThis.fetch = async (url) =>
                    url === "/vault/api/auth/status"
                        ? response(200, status)
                        : response(code, {
                              message: "Fictional lock response",
                              import_error: {
                                  phase: "source_query",
                                  category: "network_error",
                              },
                          });
                await assert.rejects(
                    security.request(
                        "/vault/api/imports/monday/next",
                        "POST",
                        {},
                        true,
                    ),
                    (error) => {
                        assert.equal(error.code, code);
                        assert.equal(error.importFailure, undefined);
                        return true;
                    },
                );
                assert.equal(security.currentGeneration(generation), false);
                assert.equal(security.isUnlocked(), false);
                await security.refreshStatus();
                assert.equal(security.isUnlocked(), false);
            }
        },
    );

    await t.test(
        "an old in-flight response cannot revive content after expiry and a different server grant",
        async () => {
            grant();
            const generation = security.securityGeneration();
            let release;
            globalThis.fetch = async () =>
                new Promise((resolve) => {
                    release = resolve;
                });
            const pending = security.request(
                "/vault/api/imports/monday/next",
                "POST",
                {},
                true,
            );
            security.clearSensitive(true);
            grant();
            release(response(200, { state: "verified", accepted: 1 }));
            await assert.rejects(pending, (error) => error.code === 423);
            assert.equal(security.currentGeneration(generation), false);
            assert.equal(
                security.isUnlocked(),
                true,
                "only the new server grant remains usable",
            );
        },
    );
});
