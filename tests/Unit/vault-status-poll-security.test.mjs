// Actual frontend module with fictional responses only: no browser, provider,
// database, credentials, application environment or Vault content.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
import { createRenderer, nextTick } from "vue";

const root = fileURLToPath(new URL("../..", import.meta.url));
const response = (code, value) =>
    new Response(JSON.stringify(value), {
        status: code,
        headers: { "Content-Type": "application/json" },
    });
function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((yes, no) => {
        resolve = yes;
        reject = no;
    });
    return { promise, resolve, reject };
}
async function settled() {
    await new Promise((resolve) => setImmediate(resolve));
    await nextTick();
}

test("Vault status failures belong to their original poll, including navigation", async (t) => {
    const emptyEnv = mkdtempSync(path.join(tmpdir(), "vault-status-env-"));
    const old = {
        document: globalThis.document,
        window: globalThis.window,
        fetch: globalThis.fetch,
        channel: globalThis.BroadcastChannel,
        now: Object.getOwnPropertyDescriptor(performance, "now"),
    };
    const events = new Map();
    const channels = [];
    globalThis.document = {
        documentElement: { lang: "en", dataset: {} },
        visibilityState: "visible",
        cookie: "",
        querySelectorAll: () => [],
        addEventListener: (kind, callback) => events.set(kind, callback),
        removeEventListener: (kind) => events.delete(kind),
    };
    globalThis.window = {
        addEventListener: (kind, callback) => events.set(kind, callback),
        removeEventListener: (kind) => events.delete(kind),
    };
    globalThis.BroadcastChannel = class {
        messages = [];
        constructor() {
            channels.push(this);
        }
        postMessage(message) {
            this.messages.push(message);
        }
        close() {}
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
        if (old.now) Object.defineProperty(performance, "now", old.now);
        else delete performance.now;
        globalThis.document = old.document;
        globalThis.window = old.window;
        globalThis.fetch = old.fetch;
        globalThis.BroadcastChannel = old.channel;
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
    function status() {
        elapsed = 0;
        const issued = Date.UTC(2026, 0, 1) + ++grantIndex * 1000;
        return {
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
    }
    function grant() {
        const next = status();
        security.adoptStatus(next);
        assert.equal(security.isUnlocked(), true);
        return next;
    }

    const renderer = createRenderer({
        createElement: (type) => ({ type, children: [] }),
        createText: (text) => ({ text }),
        createComment: (text) => ({ text }),
        setText: (node, text) => (node.text = text),
        setElementText: (node, text) => (node.text = text),
        parentNode: (node) => node.parent,
        nextSibling: () => null,
        patchProp() {},
        insert(node, parent) {
            node.parent = parent;
            parent.children.push(node);
        },
        remove(node) {
            const siblings = node.parent?.children;
            if (siblings) siblings.splice(siblings.indexOf(node), 1);
        },
    });
    const mount = (cleaner = () => {}) => {
        const app = renderer.createApp({
            setup() {
                security.useVaultSecurity(cleaner);
                return () => null;
            },
        });
        app.mount({ children: [] });
        return app;
    };

    for (const code of [401, 403, 404, 419, 423, 500, 503, "network"]) {
        await t.test(
            `obsolete ${code} poll cannot lock a successful factor result`,
            async () => {
                const prior = deferred();
                globalThis.fetch = async (url) => {
                    assert.equal(url, "/vault/api/auth/status");
                    return prior.promise;
                };
                const pending = security.refreshStatus();
                const next = grant();
                const generation = security.securityGeneration();
                let externalCatch = false;
                const watched = pending.catch(() => {
                    externalCatch = true;
                    security.clearSensitive(true);
                });
                if (code === "network")
                    prior.reject(new TypeError("Fictional offline poll"));
                else
                    prior.resolve(
                        response(code, {
                            message: "Fictional expired request",
                        }),
                    );
                await watched;
                assert.equal(externalCatch, false);
                assert.equal(security.isUnlocked(), true);
                assert.equal(security.currentGeneration(generation), true);
                globalThis.fetch = async () => response(200, next);
                await security.refreshStatus();
                assert.equal(
                    security.isUnlocked(),
                    true,
                    "the same server window remains usable",
                );
            },
        );
    }

    await t.test(
        "a newer status poll supersedes an older failure",
        async () => {
            const prior = deferred();
            const latest = deferred();
            let calls = 0;
            globalThis.fetch = async () =>
                ++calls === 1 ? prior.promise : latest.promise;
            const first = security.refreshStatus();
            const second = security.refreshStatus();
            latest.resolve(response(200, status()));
            await second;
            assert.equal(security.isUnlocked(), true);
            const generation = security.securityGeneration();
            prior.resolve(response(503, {}));
            await first;
            assert.equal(security.currentGeneration(generation), true);
        },
    );

    for (const code of [401, 403, 404, 419, 423, 500, 503, "network"]) {
        await t.test(`current ${code} poll still fails closed`, async () => {
            const next = grant();
            const generation = security.securityGeneration();
            globalThis.fetch = async () => {
                if (code === "network")
                    throw new TypeError("Fictional offline poll");
                return response(code, {});
            };
            await assert.rejects(security.refreshStatus());
            assert.equal(security.isUnlocked(), false);
            assert.equal(security.currentGeneration(generation), false);
            globalThis.fetch = async () => response(200, next);
            await security.refreshStatus();
            assert.equal(
                security.isUnlocked(),
                false,
                "polling cannot revive the blocked expiry",
            );
        });
    }

    await t.test(
        "ordinary exported auth requests retain immediate fail-closed handling",
        async () => {
            grant();
            globalThis.fetch = async () => response(503, {});
            await assert.rejects(security.request("/vault/api/auth/status"));
            assert.equal(security.isUnlocked(), false);
        },
    );

    await t.test(
        "an optional activity failure wipes content and preserves a safe global reason",
        async () => {
            const initial = status();
            globalThis.fetch = async () => response(200, initial);
            let wipes = 0;
            const app = mount(() => {
                wipes++;
            });
            try {
                await settled();
                const next = grant();
                const before = wipes;
                globalThis.fetch = async () =>
                    new Response("<html>fictional-secret-token</html>", {
                        status: 503,
                        headers: {
                            "X-Arbitrary-Secret": "fictional-secret-header",
                        },
                    });
                await assert.rejects(
                    security.request(
                        "/vault/api/imports/monday/activity?private=fictional-secret-query",
                        "GET",
                        undefined,
                        true,
                    ),
                );
                assert.equal(security.isUnlocked(), false);
                assert.equal(wipes, before + 1);
                assert.deepEqual(security.vaultFailure.value, {
                    service: "ACTIVITY_STATUS",
                    status: 503,
                });
                assert.equal(
                    JSON.stringify(security.vaultFailure.value).includes(
                        "fictional",
                    ),
                    false,
                );
                globalThis.fetch = async () => response(503, {});
                await assert.rejects(security.refreshStatus());
                assert.equal(
                    security.vaultFailure.value.service,
                    "ACTIVITY_STATUS",
                );
                globalThis.fetch = async () => response(200, next);
                await security.refreshStatus();
                assert.equal(security.isUnlocked(), false);
                assert.equal(
                    security.vaultFailure.value.service,
                    "ACTIVITY_STATUS",
                );
                grant();
                assert.equal(security.vaultFailure.value, null);
            } finally {
                app.unmount();
            }
        },
    );

    await t.test(
        "an obsolete poll cannot replace the current lock reason",
        async () => {
            grant();
            const prior = deferred();
            globalThis.fetch = async () => prior.promise;
            const pending = security.refreshStatus();
            globalThis.fetch = async () => response(403, {});
            await assert.rejects(
                security.request(
                    "/vault/api/board-history",
                    "GET",
                    undefined,
                    true,
                ),
            );
            const currentReason = security.vaultFailure.value;
            prior.resolve(
                response(503, { message: "fictional private message" }),
            );
            await pending;
            assert.deepEqual(security.vaultFailure.value, currentReason);
            assert.deepEqual(currentReason, {
                service: "BOARD_HISTORY_STATUS",
                status: 403,
            });
        },
    );

    await t.test(
        "stale protected errors keep fail-closed semantics without replacing a newer reason",
        async () => {
            grant();
            const prior = deferred();
            globalThis.fetch = async () => prior.promise;
            const pending = security.request(
                "/vault/api/imports/monday/activity",
            );
            grant();
            globalThis.fetch = async () => response(423, {});
            await assert.rejects(
                security.request("/vault/api/imports/monday/boards"),
            );
            prior.resolve(response(503, {}));
            await assert.rejects(pending);
            assert.equal(security.isUnlocked(), false);
            assert.deepEqual(security.vaultFailure.value, {
                service: "BOARD_STATUS",
                status: 423,
            });
        },
    );

    await t.test(
        "diagnostic aliases never retain record identifiers or unknown paths",
        async () => {
            for (const [url, service] of [
                [
                    "/vault/api/items/fictional-private-id/content",
                    "ITEM_CONTENT",
                ],
                ["/vault/api/unknown/fictional-private-id", "UNKNOWN"],
                ["__proto__", "UNKNOWN"],
            ]) {
                grant();
                globalThis.fetch = async () =>
                    response(404, { token: "fictional" });
                await assert.rejects(security.request(url));
                assert.deepEqual(security.vaultFailure.value, {
                    service,
                    status: 404,
                });
            }
        },
    );

    await t.test(
        "a normal manual lock clears a previous failure reason",
        async () => {
            grant();
            globalThis.fetch = async () => response(503, {});
            await assert.rejects(security.request("/vault/api/options"));
            assert.equal(security.vaultFailure.value.service, "OPTIONS");
            globalThis.fetch = async () =>
                response(200, {
                    ...status(),
                    unlocked: false,
                    expires_at: null,
                });
            await security.lockVault();
            assert.equal(security.isUnlocked(), false);
            assert.equal(security.vaultFailure.value, null);
        },
    );

    await t.test(
        "a current server lock explains an early loss of the live grant",
        async () => {
            const next = grant();
            globalThis.fetch = async () =>
                response(200, { ...next, unlocked: false });
            await security.refreshStatus();
            assert.equal(security.isUnlocked(), false);
            assert.deepEqual(security.vaultFailure.value, {
                service: "AUTH_STATUS",
                status: 200,
            });
            globalThis.fetch = async () => response(200, next);
            await security.refreshStatus();
            assert.equal(security.isUnlocked(), false);
            assert.equal(security.vaultFailure.value.status, 200);
        },
    );

    await t.test(
        "a Return remount still observes the server locking a live grant",
        async () => {
            const next = grant();
            globalThis.fetch = async () => response(200, next);
            const previous = mount();
            await settled();
            previous.unmount();
            const poll = deferred();
            globalThis.fetch = async () => poll.promise;
            const current = mount();
            try {
                assert.equal(
                    security.isUnlocked(),
                    false,
                    "the remount is not ready yet",
                );
                poll.resolve(response(200, { ...next, unlocked: false }));
                await settled();
                assert.equal(security.isUnlocked(), false);
                assert.deepEqual(security.vaultFailure.value, {
                    service: "AUTH_STATUS",
                    status: 200,
                });
            } finally {
                current.unmount();
            }
        },
    );

    await t.test(
        "an obsolete server-lock response cannot replace a fresh grant or current reason",
        async () => {
            grant();
            const prior = deferred();
            globalThis.fetch = async () => prior.promise;
            const pending = security.refreshStatus();
            const next = grant();
            prior.resolve(response(200, { ...next, unlocked: false }));
            await pending;
            assert.equal(security.isUnlocked(), true);
            assert.equal(security.vaultFailure.value, null);

            const older = deferred();
            globalThis.fetch = async () => older.promise;
            const obsolete = security.refreshStatus();
            globalThis.fetch = async () => response(503, {});
            await assert.rejects(
                security.request("/vault/api/imports/monday/activity"),
            );
            older.resolve(response(200, { ...next, unlocked: false }));
            await obsolete;
            assert.deepEqual(security.vaultFailure.value, {
                service: "ACTIVITY_STATUS",
                status: 503,
            });
        },
    );

    await t.test(
        "normal expiry and an initially locked status do not create a failure notice",
        async () => {
            const next = grant();
            elapsed = 300001;
            globalThis.fetch = async () =>
                response(200, { ...next, unlocked: false });
            await security.refreshStatus();
            assert.equal(security.isUnlocked(), false);
            assert.equal(security.vaultFailure.value, null);
            await security.refreshStatus();
            assert.equal(security.vaultFailure.value, null);
        },
    );

    await t.test(
        "ignoring an old failure never extends the original 300-second deadline",
        async () => {
            const prior = deferred();
            globalThis.fetch = async () => prior.promise;
            const pending = security.refreshStatus();
            grant();
            elapsed = 250000;
            prior.reject(new TypeError("Fictional delayed failure"));
            await pending;
            assert.equal(security.isUnlocked(), true);
            elapsed = 300001;
            assert.equal(security.isUnlocked(), false);
        },
    );

    await t.test(
        "an unmounted page's failed poll cannot invalidate the remounted Vault",
        async () => {
            for (const code of [503, "network"]) {
                const prior = deferred();
                const latest = deferred();
                let calls = 0;
                globalThis.fetch = async () =>
                    ++calls === 1 ? prior.promise : latest.promise;
                const previous = mount();
                await nextTick();
                previous.unmount();
                const current = mount();
                try {
                    await nextTick();
                    latest.resolve(response(200, status()));
                    await settled();
                    assert.equal(security.isUnlocked(), true);
                    const generation = security.securityGeneration();
                    if (code === "network")
                        prior.reject(
                            new TypeError("Fictional old page failure"),
                        );
                    else prior.resolve(response(code, {}));
                    await settled();
                    assert.equal(security.currentGeneration(generation), true);
                    assert.equal(security.isUnlocked(), true);
                } finally {
                    current.unmount();
                }
            }
        },
    );
    await t.test(
        "expiry messages target only the expired window and clear its sensitive operations",
        async () => {
            const previous = status();
            globalThis.fetch = async () => response(200, previous);
            let wipes = 0;
            const app = mount(() => {
                wipes++;
            });
            try {
                await settled();
                const channel = channels.at(-1);
                const fresh = grant();
                const generation = security.securityGeneration();
                const before = wipes;
                let signal;
                globalThis.fetch = async (_url, options) => {
                    signal = options.signal;
                    return new Promise((_resolve, reject) => {
                        signal.addEventListener("abort", () =>
                            reject(
                                new DOMException(
                                    "Fictional cleared request",
                                    "AbortError",
                                ),
                            ),
                        );
                    });
                };
                const pending = security.request(
                    "/vault/api/items/fictional/content",
                    "POST",
                    {},
                    true,
                );
                const rejected = assert.rejects(pending, {
                    name: "AbortError",
                });
                for (const expires_at of [
                    previous.expires_at,
                    "invalid date",
                    null,
                ]) {
                    channel.onmessage({
                        data: { kind: "expired", expires_at },
                    });
                    assert.equal(security.currentGeneration(generation), true);
                    assert.equal(signal.aborted, false);
                    assert.equal(wipes, before);
                }
                channel.onmessage({
                    data: { kind: "expired", expires_at: fresh.expires_at },
                });
                await rejected;
                assert.equal(security.isUnlocked(), false);
                assert.equal(security.currentGeneration(generation), false);
                assert.equal(signal.aborted, true);
                assert.equal(wipes, before + 1);
                globalThis.fetch = async () => response(200, fresh);
                await security.refreshStatus();
                assert.equal(
                    security.isUnlocked(),
                    false,
                    "the expired window cannot be restored by a status refresh",
                );
            } finally {
                app.unmount();
            }
        },
    );

    await t.test(
        "automatic expiry identifies its window while explicit manual lock stays unscoped",
        async () => {
            const previous = status();
            globalThis.fetch = async () => response(200, previous);
            const app = mount();
            try {
                await settled();
                const channel = channels.at(-1);
                elapsed = 300001;
                events.get("visibilitychange")();
                await settled();
                assert.equal(security.isUnlocked(), false);
                assert.ok(
                    channel.messages.some(
                        (message) =>
                            message.kind === "expired" &&
                            message.expires_at === previous.expires_at,
                    ),
                );
                assert.equal(
                    channel.messages.some(
                        (message) => message.kind === "locked",
                    ),
                    false,
                );
                const fresh = grant();
                channel.onmessage({
                    data: { kind: "expired", expires_at: previous.expires_at },
                });
                assert.equal(security.isUnlocked(), true);
                const generation = security.securityGeneration();
                channel.onmessage({ data: { kind: "locked" } });
                assert.equal(security.isUnlocked(), false);
                assert.equal(security.currentGeneration(generation), false);
                globalThis.fetch = async () => response(200, fresh);
                await security.refreshStatus();
                assert.equal(security.isUnlocked(), false);

                const manual = grant();
                const backend = deferred();
                globalThis.fetch = async (url, options) => {
                    assert.equal(url, "/vault/api/auth/lock");
                    assert.equal(options.method, "POST");
                    return backend.promise;
                };
                const locking = security.lockVault();
                assert.equal(
                    security.isUnlocked(),
                    false,
                    "manual lock clears before the backend acknowledges",
                );
                assert.deepEqual(channel.messages.at(-1), { kind: "locked" });
                backend.resolve(
                    response(200, {
                        ...manual,
                        unlocked: false,
                        expires_at: null,
                    }),
                );
                await locking;
                assert.equal(security.isUnlocked(), false);
            } finally {
                app.unmount();
            }
        },
    );
});
