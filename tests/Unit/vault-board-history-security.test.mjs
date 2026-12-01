// Real parsers/controllers/downloader; all payloads and fetch/DOM objects are fictional.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, rmSync, readFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { createServer } from "vite";
const root = fileURLToPath(new URL("../..", import.meta.url));
const transfer = "00000000-0000-4000-8000-000000000001";
const metadata = {
    mapping_id: 42,
    board_id: "12345678901234567",
    post_id: "22345678901234567",
    reply_count: 1,
    asset_count: 2,
};
const page = () => ({ entries: [{ ...metadata }], next_after: null });
const original = (id, assets = []) => ({
    id,
    body: "  <b>FICTIONAL</b>\u0000\n<svg onload='fictional'>",
    creator_id: "-4",
    creator_name: "Fictional writer",
    created_at: "2023-02-01",
    updated_at: null,
    assets: assets.map((id) => ({ id })),
});
const entry = () => ({
    kind: "board-thread",
    source: { board_id: metadata.board_id, post_id: metadata.post_id },
    originals: {
        board_id: metadata.board_id,
        post: {
            ...original(metadata.post_id, ["33333333333333333"]),
            item_id: null,
            replies: [
                {
                    ...original("44444444444444444", ["55555555555555555"]),
                    parent_id: metadata.post_id,
                },
            ],
        },
    },
    assets: [
        {
            transfer_id: transfer,
            reply_id: "44444444444444444",
            source_index: 0,
        },
    ],
});
const deferred = () => {
    let resolve;
    const promise = new Promise((a) => (resolve = a));
    return { promise, resolve };
};
async function serverFixture(t) {
    const envDir = mkdtempSync(path.join(tmpdir(), "vault-board-history-"));
    const server = await createServer({
        root,
        envDir,
        configFile: false,
        cacheDir: path.join(envDir, "cache"),
        resolve: { alias: { "@": path.join(root, "resources/js") } },
        server: { middlewareMode: true, hmr: false, ws: false },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(async () => {
        await server.close();
        rmSync(envDir, { recursive: true, force: true });
    });
    return server;
}

test("protected board history preserves exact originals without trusting caller identities or stale reads", async (t) => {
    const server = await serverFixture(t);
    const {
        boardHistoryPage,
        boardHistoryEntry,
        createBoardHistoryController,
    } = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/board-history-state.ts",
    );
    const fixture = () => {
        const f = {
            generation: 1,
            unlocked: true,
            window: "fictional-window",
            reveals: 0,
            downloads: [],
            view: null,
            cancelled: 0,
            changes: 0,
        };
        f.list = async () => page();
        f.entry = async () => entry();
        f.controller = createBoardHistoryController({
            list: () => f.list(),
            entry: () => {
                f.reveals++;
                return f.entry();
            },
            download: async (...args) => f.downloads.push(args),
            cancelDownloads: () => f.cancelled++,
            generation: () => f.generation,
            current: (g) => f.unlocked && g === f.generation,
            window: () => f.window,
            changed: (v) => {
                f.view = v;
                f.changes++;
            },
        });
        return f;
    };
    await t.test(
        "closed metadata and hierarchy validation preserve17digit IDs, original NUL/HTML, authors and date-only strings",
        () => {
            assert.deepEqual(boardHistoryPage(page()), page());
            const data = boardHistoryEntry(entry(), metadata);
            assert.equal(data.originals.post.body, entry().originals.post.body);
            assert.equal(data.originals.post.created_at, "2023-02-01");
            assert.equal(data.originals.post.creator_id, "-4");
            assert.match(JSON.stringify(data.originals), /\\u0000/);
            assert.equal(data.source.board_id, metadata.board_id);
            const nullBody = entry();
            nullBody.originals.post.body = null;
            nullBody.originals.post.replies[0].body = null;
            nullBody.originals.post.creator_id = "-999";
            const nullable = boardHistoryEntry(nullBody, metadata);
            assert.equal(nullable.originals.post.body, null);
            assert.equal(nullable.originals.post.replies[0].body, null);
            assert.equal(nullable.originals.post.creator_id, "-999");
            for (const bad of [
                { ...page(), name: "raw" },
                { ...page(), next_after: 42 },
                { ...page(), entries: [metadata, metadata] },
                { ...page(), entries: [{ ...metadata, mapping_id: "42" }] },
            ])
                assert.throws(() => boardHistoryPage(bad));
            const mutations = [
                (x) => (x.source.board_id = "99"),
                (x) => (x.originals.post.item_id = "99"),
                (x) => (x.originals.post.replies[0].parent_id = "99"),
                (x) => (x.originals.post.replies[0].id = metadata.post_id),
                (x) => (x.originals.post.body = 42),
                (x) => (x.originals.post.name = "unexpected"),
                (x) => (x.assets[0].source_index = 1),
                (x) => (x.assets[0].reply_id = "99"),
                (x) => (x.assets[0].transfer_id = "../../foreign"),
                (x) => (x.source.post_id = Number(metadata.post_id)),
            ];
            for (const change of mutations) {
                const x = entry();
                change(x);
                assert.throws(() => boardHistoryEntry(x, metadata));
            }
        },
    );
    await t.test(
        "each explicit reveal freshly reads; only current metadata and revealed asset IDs can be downloaded",
        async () => {
            const f = fixture();
            await f.controller.load();
            assert.equal(f.reveals, 0);
            await f.controller.show({ ...metadata, mapping_id: 43 });
            assert.equal(f.reveals, 0);
            await f.controller.show(metadata);
            assert.equal(f.reveals, 1);
            await f.controller.download(
                metadata,
                "00000000-0000-4000-8000-000000000099",
            );
            assert.equal(f.downloads.length, 0);
            await f.controller.download(metadata, transfer);
            assert.equal(f.downloads.length, 1);
            assert.equal(f.downloads[0][2](), true);
            f.controller.hide();
            assert.equal(f.downloads[0][2](), false);
            await f.controller.show(metadata);
            assert.equal(f.reveals, 2);
        },
    );
    await t.test(
        "hide/unmount/lock clear originals and ignore delayed reveals",
        async () => {
            const f = fixture(),
                a = deferred();
            f.entry = () => a.promise;
            await f.controller.load();
            const show = f.controller.show(metadata);
            f.controller.hide();
            assert.equal(f.view.entry, null);
            a.resolve(entry());
            await show;
            assert.equal(f.view.entry, null);
            const b = deferred();
            f.entry = () => b.promise;
            const again = f.controller.show(metadata);
            f.generation++;
            f.unlocked = false;
            f.controller.clear();
            assert.equal(f.view.page, null);
            b.resolve(entry());
            await again;
            assert.equal(f.view.entry, null);
            f.controller.dispose();
            const changes = f.changes;
            f.unlocked = true;
            await f.controller.load();
            assert.equal(f.changes, changes);
            assert.ok(f.cancelled >= 3);
        },
    );
    await t.test(
        "new grant or same-generation changed expiry cannot restore an old original",
        async () => {
            const f = fixture(),
                a = deferred();
            f.entry = () => a.promise;
            await f.controller.load();
            const show = f.controller.show(metadata);
            f.window = "different";
            a.resolve(entry());
            await show;
            assert.equal(f.view.entry, null);
            assert.equal(f.view.busy, false);
        },
    );
    await t.test(
        "source errors are fixed text and malformed entry cannot enter protected state",
        async () => {
            const f = fixture();
            await f.controller.load();
            f.entry = async () => {
                throw new Error("FICTIONAL-SECRET");
            };
            await f.controller.show(metadata);
            assert.equal(
                f.view.message,
                "Protected board history is unavailable.",
            );
            f.entry = async () => ({ ...entry(), raw: "FICTIONAL-SECRET" });
            await f.controller.show(metadata);
            assert.equal(f.view.entry, null);
            assert.doesNotMatch(JSON.stringify(f.view), /FICTIONAL-SECRET/);
        },
    );
    await t.test(
        "templates use escaped textarea originals, no HTML/media insertion or browser persistence",
        () => {
            const vue = readFileSync(
                path.join(
                    root,
                    "packages/awove/vault/resources/js/components/VaultBoardHistory.vue",
                ),
                "utf8",
            );
            assert.match(vue, /:value="original"/);
            assert.match(
                vue,
                /readonly data-vault-sensitive|readonly\s+data-vault-sensitive/,
            );
            assert.doesNotMatch(
                vue,
                /v-html|innerHTML|<iframe|<img|localStorage|sessionStorage/,
            );
            assert.match(vue, /onBeforeUnmount/);
        },
    );
});

test("board TXT/image downloads keep Vault fail-closed and revoke every ephemeral blob", async (t) => {
    const oldDocument = globalThis.document,
        oldFetch = globalThis.fetch,
        createURL = URL.createObjectURL,
        revokeURL = URL.revokeObjectURL;
    let clicked = 0,
        created = 0,
        revoked = 0;
    let lastAnchor = null;
    globalThis.document = {
        documentElement: { lang: "en", dataset: {} },
        cookie: "XSRF-TOKEN=fictional-xsrf",
        querySelectorAll: () => [],
        createElement: () =>
            (lastAnchor = { click: () => clicked++, remove() {} }),
    };
    URL.createObjectURL = () => {
        created++;
        return "blob:fictional-board";
    };
    URL.revokeObjectURL = () => revoked++;
    const server = await serverFixture(t);
    const security = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/security.ts",
    );
    const { createBoardDownloader } = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/board-history-download.ts",
    );
    const downloader = createBoardDownloader();
    let issued = 0;
    const grant = () => {
        const now = Date.now() + ++issued;
        security.adoptStatus({
            enrolled: true,
            approved: true,
            unlocked: true,
            issued_at: new Date(now).toISOString(),
            expires_at: new Date(now + 300000).toISOString(),
            server_now: new Date(now).toISOString(),
            step: "email_start",
            challenge_id: null,
            dev_question_mode: false,
            question: null,
            can_admin: true,
        });
    };
    t.after(() => {
        downloader.clear();
        security.clearSensitive(true);
        globalThis.document = oldDocument;
        globalThis.fetch = oldFetch;
        URL.createObjectURL = createURL;
        URL.revokeObjectURL = revokeURL;
    });
    await t.test(
        "only explicit authenticated same-origin POSTs download TXT and safe images with neutral names",
        async () => {
            grant();
            const calls = [];
            globalThis.fetch = async (url, options) => {
                calls.push({ url, options });
                return new Response("FICTIONAL", {
                    headers: {
                        "Content-Type": url.endsWith("export")
                            ? "text/plain; charset=UTF-8"
                            : "application/octet-stream",
                        "Content-Disposition":
                            'attachment; filename="arbitrary-label"',
                    },
                });
            };
            await downloader.download(42, null, () => true);
            assert.equal(lastAnchor.download, "protected-board-thread.txt");
            await downloader.download(42, transfer, () => true);
            assert.equal(lastAnchor.download, "protected-board-image");
            assert.equal(clicked, 2);
            assert.equal(created, 2);
            assert.equal(revoked, 2);
            for (const { url, options } of calls) {
                assert.match(url, /^\/vault\/api\/board-history\/42\//);
                assert.equal(options.method, "POST");
                assert.equal(options.cache, "no-store");
                assert.equal(options.credentials, "same-origin");
                assert.equal(options.headers["X-XSRF-TOKEN"], "fictional-xsrf");
                assert.equal(options.body, undefined);
            }
        },
    );
    await t.test(
        "late grant revocation or closed view cannot create a blob or click",
        async () => {
            grant();
            const a = deferred();
            globalThis.fetch = () => a.promise;
            const run = downloader.download(42, null, () => true);
            security.clearSensitive(true);
            downloader.clear();
            a.resolve(
                new Response("FICTIONAL", {
                    headers: { "Content-Type": "text/plain" },
                }),
            );
            await assert.rejects(run);
            assert.equal(clicked, 2);
            grant();
            let valid = true;
            globalThis.fetch = async () => {
                valid = false;
                return new Response("FICTIONAL", {
                    headers: { "Content-Type": "text/plain" },
                });
            };
            await assert.rejects(downloader.download(42, null, () => valid));
            assert.equal(created, 2);
        },
    );
    await t.test(
        "revocation while reading the body also refuses before objectURL creation",
        async () => {
            grant();
            const a = deferred();
            globalThis.fetch = async () => ({
                ok: true,
                status: 200,
                headers: new Headers({ "Content-Type": "text/plain" }),
                blob: () => a.promise,
            });
            const run = downloader.download(42, null, () => true);
            await new Promise((r) => setImmediate(r));
            security.clearSensitive(true);
            downloader.clear();
            a.resolve(new Blob(["FICTIONAL"]));
            await assert.rejects(run);
            assert.equal(created, 2);
        },
    );
    await t.test(
        "auth/readiness statuses lock, while operational502 preserves the existing fixed grant",
        async () => {
            for (const status of [401, 403, 404, 419, 423, 503]) {
                grant();
                globalThis.fetch = async () =>
                    new Response("FICTIONAL-UPSTREAM-ERROR", { status });
                await assert.rejects(downloader.download(42, null, () => true));
                assert.equal(security.isUnlocked(), false);
            }
            grant();
            const generation = security.securityGeneration();
            globalThis.fetch = async () =>
                new Response("FICTIONAL-UPSTREAM-ERROR", { status: 502 });
            await assert.rejects(downloader.download(42, null, () => true));
            assert.equal(security.currentGeneration(generation), true);
        },
    );
    await t.test(
        "unapproved identifiers and HTML/SVG responses never become downloads",
        async () => {
            grant();
            let calls = 0;
            globalThis.fetch = async () => {
                calls++;
                return new Response("FICTIONAL", {
                    headers: { "Content-Type": "text/html" },
                });
            };
            await assert.rejects(downloader.download(0, null, () => true));
            await assert.rejects(
                downloader.download(42, "../../foreign", () => true),
            );
            assert.equal(calls, 0);
            await assert.rejects(downloader.download(42, null, () => true));
            globalThis.fetch = async () =>
                new Response("<svg/>", {
                    headers: { "Content-Type": "image/svg+xml" },
                });
            await assert.rejects(downloader.download(42, transfer, () => true));
            assert.equal(clicked, 2);
            assert.equal(created, revoked);
        },
    );
});
