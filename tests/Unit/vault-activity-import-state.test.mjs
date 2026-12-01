// Actual UI coordinator, fictional deferred requests only; no Source, SQL, browser or real environment.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
const root = fileURLToPath(new URL("../..", import.meta.url));
const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });
    return { promise, resolve, reject };
};
const progress = (accepted = 0, pending = 250, blocked = 0) => ({
    total: accepted + pending + blocked,
    accepted,
    pending,
    blocked,
    pending_request_key: null,
    source_configured: true,
    minimum_remaining_seconds: 45,
    maximum_per_request: 100,
    migration_complete: false,
});
const result = (accepted, pending, extra = {}) => ({
    ...progress(accepted, pending),
    state: pending ? "verified" : "complete",
    accepted_in_request: Math.min(100, accepted),
    replayed: false,
    ...extra,
});

test("protected activity import stays serial within its original grant and preserves ambiguous requests", async (t) => {
    const envDir = mkdtempSync(path.join(tmpdir(), "vault-activity-state-"));
    const server = await createServer({
        root,
        envDir,
        configFile: false,
        cacheDir: path.join(envDir, "cache"),
        server: { middlewareMode: true, hmr: false, ws: false },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(async () => {
        await server.close();
        rmSync(envDir, { recursive: true, force: true });
    });
    const { createActivityImportController, activityImportProgress } =
        await server.ssrLoadModule(
            "/packages/awove/vault/resources/js/activity-import-state.ts",
        );
    function fixture() {
        const f = {
            generation: 1,
            window: "fictional-original-grant",
            remaining: 300,
            unlocked: true,
            calls: [],
            reads: 0,
            imported: 0,
            keys: 0,
            view: null,
        };
        f.read = async () => progress();
        f.next = async () => result(100, 150);
        f.controller = createActivityImportController({
            read: () => {
                f.reads++;
                return f.read();
            },
            next: (key) => {
                f.calls.push(key);
                return f.next(key);
            },
            generation: () => f.generation,
            current: (g) => f.unlocked && g === f.generation,
            window: () => f.window,
            remaining: () => f.remaining,
            newKey: () =>
                `00000000-0000-4000-8000-${String(++f.keys).padStart(12, "0")}`,
            changed: (v) => {
                f.view = v;
            },
            imported: () => f.imported++,
            failureLabel: () => "FIXED-SAFE-FAILURE",
        });
        return f;
    }
    await t.test(
        "closed progress DTO refuses raw fields, partition drift and relaxed limits",
        () => {
            assert.equal(
                activityImportProgress(progress()).maximum_per_request,
                100,
            );
            for (const bad of [
                {
                    ...progress(),
                    data: "FICTIONAL-SECRET https://fictional.test/?token=do-not-show",
                },
                { ...progress(), pending: 249 },
                { ...progress(), total: "250" },
                { ...progress(), maximum_per_request: 5 },
                { ...progress(), minimum_remaining_seconds: 0 },
                { ...progress(), migration_complete: true },
                { ...progress(), blocked_reason: "arbitrary-upstream-text" },
                { ...result(100, 150), accepted_in_request: 101 },
                {
                    ...result(100, 150),
                    pending_request_key: "11111111-1111-4111-8111-111111111111",
                },
            ])
                assert.throws(() =>
                    activityImportProgress(bad, "state" in bad),
                );
        },
    );
    await t.test(
        "status does not import; one explicit page handles100 and settles its UUID",
        async () => {
            const f = fixture();
            assert.equal(f.calls.length, 0);
            await f.controller.load();
            assert.equal(f.calls.length, 0);
            await f.controller.run();
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.progress.accepted, 100);
            await f.controller.run();
            assert.equal(f.calls.length, 2);
            assert.notEqual(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "explicit continuation awaits each request and stops before the45second reserve",
        async () => {
            const f = fixture();
            const a = deferred();
            const b = deferred();
            f.next = () => (f.calls.length === 1 ? a.promise : b.promise);
            await f.controller.load();
            const running = f.controller.run(true);
            assert.equal(f.calls.length, 1);
            await f.controller.run(true);
            assert.equal(
                f.calls.length,
                1,
                "no concurrent click can dispatch another request",
            );
            a.resolve(result(100, 150));
            await new Promise((r) => setImmediate(r));
            assert.equal(f.calls.length, 2);
            f.remaining = 45;
            b.resolve(result(200, 50));
            await running;
            assert.equal(f.calls.length, 2);
            assert.match(f.view.message, /Not enough time/);
            await f.controller.run(true);
            assert.equal(f.calls.length, 2);
        },
    );
    await t.test(
        "cancel waits for the current transport, ignores late response and replays its retained UUID",
        async () => {
            const f = fixture();
            const a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const running = f.controller.run(true);
            f.controller.cancel();
            assert.equal(f.view.busy, true);
            assert.equal(f.view.progress, null);
            await f.controller.run();
            assert.equal(f.calls.length, 1);
            a.resolve(result(100, 150));
            await running;
            assert.equal(f.view.progress, null);
            assert.equal(f.imported, 0);
            f.read = async () => progress(100, 150);
            await f.controller.load();
            assert.equal(
                f.view.message,
                "Status refreshed. A retained request must be reconciled before another page.",
            );
            f.next = async () => result(100, 150, { replayed: true });
            await f.controller.run();
            assert.equal(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "a lost final-page acknowledgement can be explicitly reconciled after pending becomes zero",
        async () => {
            const f = fixture();
            const a = deferred();
            f.read = async () => progress(200, 50);
            f.next = () => a.promise;
            await f.controller.load();
            const running = f.controller.run();
            f.controller.cancel();
            a.resolve(result(250, 0, { accepted_in_request: 50 }));
            await running;
            f.read = async () => progress(250, 0);
            await f.controller.load();
            assert.equal(f.view.progress.pending, 0);
            assert.equal(f.view.retained_request, true);
            await f.controller.run(true);
            assert.equal(
                f.calls.length,
                1,
                "final-page replay is explicit, never a continuation loop",
            );
            f.next = async () =>
                result(250, 0, { accepted_in_request: 50, replayed: true });
            await f.controller.run();
            assert.equal(f.calls[0], f.calls[1]);
            assert.equal(f.view.retained_request, false);
            assert.equal(
                f.view.message,
                "All approved source events have been retained.",
            );
            await f.controller.run();
            assert.equal(f.calls.length, 2);
        },
    );
    await t.test(
        "grant clearing drops metadata and a new grant cannot resurrect or continue the old run",
        async () => {
            const f = fixture();
            const a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const running = f.controller.run(true);
            f.unlocked = false;
            f.generation++;
            f.controller.clear();
            assert.equal(f.view.progress, null);
            assert.equal(f.view.message, "");
            f.unlocked = true;
            f.window = "fictional-new-grant";
            a.resolve(result(100, 150));
            await running;
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.progress, null);
            assert.equal(f.imported, 0);
            await f.controller.load();
            f.next = async () => result(100, 150, { replayed: true });
            await f.controller.run();
            assert.equal(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "even a changed expiry with the same generation stops original-window continuation",
        async () => {
            const f = fixture();
            const a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const running = f.controller.run(true);
            f.window = "different-window-same-generation";
            a.resolve(result(100, 150));
            await running;
            assert.equal(f.calls.length, 1);
            assert.equal(f.imported, 0);
            assert.equal(f.view.progress.accepted, 0);
        },
    );
    await t.test(
        "stale status responses cannot replace a newer status or pending UUID",
        async () => {
            const f = fixture();
            const a = deferred();
            const b = deferred();
            f.read = () => (f.reads === 1 ? a.promise : b.promise);
            const first = f.controller.load();
            const second = f.controller.load();
            const key = "11111111-1111-4111-8111-111111111111";
            b.resolve({ ...progress(100, 150), pending_request_key: key });
            await second;
            a.resolve(progress());
            await first;
            assert.equal(f.view.progress.accepted, 100);
            await f.controller.run();
            assert.equal(f.calls[0], key);
        },
    );
    await t.test(
        "operational failure is fixed text, no retry and keeps its key through a null status",
        async () => {
            const f = fixture();
            f.next = async () => {
                throw new Error("FICTIONAL-SOURCE-SECRET");
            };
            await f.controller.load();
            await f.controller.run(true);
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.message, "FIXED-SAFE-FAILURE");
            await f.controller.load();
            f.next = async () => result(100, 150);
            await f.controller.run();
            assert.equal(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "settled review_required clears its key and stops continuation without blocking later pages",
        async () => {
            const f = fixture();
            await f.controller.load();
            f.next = async () => ({
                ...result(0, 249),
                ...progress(0, 249, 1),
                accepted_in_request: 0,
                state: "review_required",
                blocked_reason: "conflict",
            });
            await f.controller.run(true);
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.progress.blocked, 1);
            assert.match(f.view.message, /operator review/);
            f.next = async () => ({
                ...result(100, 149),
                ...progress(100, 149, 1),
            });
            await f.controller.run();
            assert.notEqual(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "malformed acknowledgement cannot erase a retained request or leak unexpected content",
        async () => {
            const f = fixture();
            f.next = async () => ({
                ...result(100, 150),
                data: "FICTIONAL-SOURCE-SECRET",
            });
            await f.controller.load();
            await f.controller.run(true);
            assert.equal(f.view.message, "FIXED-SAFE-FAILURE");
            assert.equal(f.view.progress.accepted, 0);
            f.next = async () => result(100, 150);
            await f.controller.run();
            assert.equal(f.calls[0], f.calls[1]);
        },
    );
    await t.test(
        "a settled page without accounting progress cannot spin a continuous loop",
        async () => {
            const f = fixture();
            f.next = async () => ({
                ...result(0, 250),
                accepted_in_request: 0,
            });
            await f.controller.load();
            await f.controller.run(true);
            assert.equal(f.calls.length, 1);
            assert.match(f.view.message, /Review the status/);
        },
    );
});
