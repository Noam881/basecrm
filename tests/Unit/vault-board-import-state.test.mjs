// Actual production coordinator with fictional promises only: no Source, SQL, browser or environment.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
const root = fileURLToPath(new URL("../..", import.meta.url));
const keys = Array.from(
    { length: 5 },
    (_, i) => `00000000-0000-4000-8000-${String(i + 1).padStart(12, "0")}`,
);
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });
    return { promise, resolve, reject };
};
const progress = (threads = 0, assets = 0, extra = {}) => ({
    threads_total: 2,
    threads_accepted: threads,
    asset_total: 2,
    assets_accepted: assets,
    pending_thread_request_key: threads < 2 ? keys[threads] : null,
    pending_asset_request_key: assets < 2 ? keys[assets + 2] : null,
    reconciliation_required: false,
    source_configured: true,
    minimum_remaining_seconds: 85,
    migration_complete: false,
    ...extra,
});
const result = (threads, assets, extra = {}) => ({
    ...progress(threads, assets),
    state: "verified",
    replayed: false,
    ...extra,
});
test("board import uses only server keys in the fixed grant and serializes both phases", async (t) => {
    const envDir = mkdtempSync(path.join(tmpdir(), "vault-board-state-"));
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
    const { createBoardImportController, boardImportProgress } =
        await server.ssrLoadModule(
            "/packages/awove/vault/resources/js/board-import-state.ts",
        );
    function fixture() {
        const f = {
            generation: 1,
            window: "fictional-original",
            remaining: 300,
            unlocked: true,
            calls: [],
            reads: 0,
            imported: 0,
            view: null,
            changes: 0,
        };
        f.read = async () => progress();
        f.next = async () => result(1, 0);
        f.controller = createBoardImportController({
            read: () => {
                f.reads++;
                return f.read();
            },
            next: (phase, key) => {
                f.calls.push({ phase, key });
                return f.next(phase, key);
            },
            generation: () => f.generation,
            current: (g) => f.unlocked && g === f.generation,
            window: () => f.window,
            remaining: () => f.remaining,
            changed: (v) => {
                f.view = v;
                f.changes++;
            },
            imported: () => f.imported++,
            failureLabel: () => "FIXED-SAFE-FAILURE",
        });
        return f;
    }
    await t.test(
        "closed metadata parser refuses raw values, malformed counters and relaxed reserve",
        () => {
            assert.equal(
                boardImportProgress(progress()).minimum_remaining_seconds,
                85,
            );
            for (const bad of [
                { ...progress(), body: "FICTIONAL-SECRET" },
                { ...progress(), threads_accepted: 3 },
                { ...progress(), asset_total: "2" },
                { ...progress(), pending_thread_request_key: null },
                { ...progress(), pending_asset_request_key: "source-id" },
                { ...progress(), minimum_remaining_seconds: 45 },
                { ...progress(), migration_complete: true },
                { ...result(1, 0), state: "anything" },
                { ...result(1, 0), replayed: 1 },
            ])
                assert.throws(() => boardImportProgress(bad, "state" in bad));
        },
    );
    await t.test(
        "GET never imports; explicit request sends exactly its server-issued phase and key",
        async () => {
            const f = fixture();
            await f.controller.load();
            assert.equal(f.calls.length, 0);
            await f.controller.run("threads");
            assert.deepEqual(f.calls, [{ phase: "threads", key: keys[0] }]);
            assert.equal(f.view.progress.threads_accepted, 1);
            await f.controller.run("threads");
            assert.equal(f.calls[1].key, keys[1]);
        },
    );
    await t.test(
        "continuous requests stay serial and stop at85 seconds without changing expiry",
        async () => {
            const f = fixture(),
                a = deferred(),
                b = deferred();
            f.next = () => (f.calls.length === 1 ? a.promise : b.promise);
            await f.controller.load();
            const run = f.controller.run("threads", true);
            await f.controller.run("assets");
            assert.equal(f.calls.length, 1);
            a.resolve(result(1, 0));
            await new Promise((r) => setImmediate(r));
            assert.equal(f.calls.length, 2);
            f.remaining = 85;
            b.resolve(result(2, 0));
            await run;
            assert.equal(f.calls.length, 2);
            assert.equal(f.window, "fictional-original");
            await f.controller.run("assets");
            assert.equal(f.calls.length, 2);
        },
    );
    await t.test(
        "cancel ignores acknowledgement until explicit same-key reconciliation even at pending0",
        async () => {
            const f = fixture(),
                a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const run = f.controller.run("threads", true);
            f.controller.cancel();
            assert.equal(f.view.busy, true);
            a.resolve(result(2, 0));
            await run;
            assert.equal(f.view.progress, null);
            assert.equal(f.view.retained_threads, true);
            f.read = async () => progress(2, 0);
            await f.controller.load();
            await f.controller.run("threads", true);
            await f.controller.run("assets");
            assert.equal(f.calls.length, 1);
            f.next = async () => result(2, 0, { replayed: true });
            await f.controller.run("threads");
            assert.equal(f.calls[1].key, keys[0]);
            assert.equal(f.view.retained_threads, false);
        },
    );
    await t.test(
        "source failure never retries and a newer server UUID cannot erase the ambiguous one",
        async () => {
            const f = fixture();
            f.next = async () => {
                throw new Error("RAW-DO-NOT-DISPLAY");
            };
            await f.controller.load();
            await f.controller.run("threads", true);
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.message, "FIXED-SAFE-FAILURE");
            f.read = async () => progress(1, 0);
            await f.controller.load();
            f.next = async () => result(1, 0, { replayed: true });
            await f.controller.run("threads");
            assert.equal(f.calls[1].key, keys[0]);
            assert.equal(f.view.retained_threads, false);
            await f.controller.run("threads");
            assert.equal(f.calls[2].key, keys[1]);
        },
    );
    await t.test(
        "lock and a new grant cannot resurrect metadata or continue the old run",
        async () => {
            const f = fixture(),
                a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const run = f.controller.run("threads", true);
            f.unlocked = false;
            f.generation++;
            f.controller.clear();
            assert.equal(f.view.progress, null);
            assert.equal(f.view.message, "");
            f.unlocked = true;
            f.window = "fictional-new";
            a.resolve(result(1, 0));
            await run;
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.progress, null);
            assert.equal(f.imported, 0);
            await f.controller.load();
            f.next = async () => result(1, 0, { replayed: true });
            await f.controller.run("threads");
            assert.equal(f.calls[1].key, keys[0]);
        },
    );
    await t.test(
        "a changed expiry with unchanged generation still invalidates the response",
        async () => {
            const f = fixture(),
                a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const run = f.controller.run("threads", true);
            f.window = "changed-expiry";
            a.resolve(result(1, 0));
            await run;
            assert.equal(f.view.progress.threads_accepted, 0);
            assert.equal(f.view.retained_threads, true);
            assert.equal(f.imported, 0);
        },
    );
    await t.test(
        "a stale GET cannot overwrite newer POST progress or its retained phase UUID",
        async () => {
            const f = fixture(),
                a = deferred(),
                b = deferred();
            f.read = () => (f.reads === 1 ? a.promise : b.promise);
            const first = f.controller.load(),
                second = f.controller.load();
            b.resolve(progress());
            await second;
            const c = deferred();
            f.next = () => c.promise;
            const run = f.controller.run("threads");
            a.resolve(progress(2, 0));
            await first;
            assert.equal(f.view.progress.threads_accepted, 0);
            c.resolve(result(1, 0));
            await run;
            assert.equal(f.view.progress.threads_accepted, 1);
            assert.equal(f.calls[0].key, keys[0]);
        },
    );
    await t.test(
        "reconciliation-required cannot count as success, clear its key or continue automatically",
        async () => {
            const f = fixture();
            f.next = async () =>
                result(0, 0, {
                    state: "reconciliation-required",
                    reconciliation_required: true,
                });
            await f.controller.load();
            await f.controller.run("threads", true);
            assert.equal(f.calls.length, 1);
            assert.equal(f.view.retained_threads, true);
            assert.equal(f.imported, 0);
            await f.controller.run("threads", true);
            assert.equal(f.calls.length, 1);
            f.next = async () => result(1, 0);
            await f.controller.run("threads");
            assert.equal(f.calls[1].key, keys[0]);
        },
    );
    await t.test(
        "malformed or regressing acknowledgement preserves the key and never displays upstream data",
        async () => {
            const f = fixture();
            f.read = async () => progress(1, 0);
            f.next = async () => result(0, 0);
            await f.controller.load();
            await f.controller.run("threads");
            assert.equal(f.view.progress.threads_accepted, 1);
            assert.equal(f.view.retained_threads, true);
            f.next = async () => ({
                ...result(2, 0),
                body: "FICTIONAL-SECRET",
            });
            await f.controller.run("threads");
            assert.equal(f.view.message, "FIXED-SAFE-FAILURE");
            assert.equal(f.view.progress.threads_accepted, 1);
            assert.equal(f.calls[0].key, f.calls[1].key);
        },
    );
    await t.test(
        "same next key or no accounting progress cannot spin a continuous loop",
        async () => {
            const f = fixture();
            f.next = async () => result(0, 0);
            await f.controller.load();
            await f.controller.run("threads", true);
            assert.equal(f.calls.length, 1);
            assert.match(f.view.message, /Review board import status/);
        },
    );
    await t.test(
        "assets also reconcile at pending0 without generating or switching UUIDs",
        async () => {
            const f = fixture();
            f.read = async () => progress(2, 1);
            f.next = async () => {
                throw new Error();
            };
            await f.controller.load();
            await f.controller.run("assets");
            f.read = async () => progress(2, 2);
            await f.controller.load();
            f.next = async () => result(2, 2, { replayed: true });
            await f.controller.run("assets");
            assert.deepEqual(f.calls, [
                { phase: "assets", key: keys[3] },
                { phase: "assets", key: keys[3] },
            ]);
            assert.equal(f.view.retained_assets, false);
        },
    );
    await t.test(
        "unmount suppresses late callbacks and all further dispatch",
        async () => {
            const f = fixture(),
                a = deferred();
            f.next = () => a.promise;
            await f.controller.load();
            const run = f.controller.run("threads", true);
            f.controller.dispose();
            const changes = f.changes;
            a.resolve(result(1, 0));
            await run;
            await f.controller.load();
            await f.controller.run("threads");
            assert.equal(f.changes, changes);
            assert.equal(f.calls.length, 1);
        },
    );
});
