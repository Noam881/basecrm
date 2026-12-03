// Real confirmation SFC and security module; fictional transport, renderer and
// monotonic clock only. No browser, application environment or provider calls.
import assert from "node:assert/strict";
import test from "node:test";
import { mkdtempSync, readFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { compileScript, parse } from "@vue/compiler-sfc";
import { createServer, transformWithEsbuild } from "vite";
import { createRenderer, nextTick } from "vue";

const root = fileURLToPath(new URL("../..", import.meta.url));
const page = path.join(
    root,
    "packages/awove/vault/resources/js/pages/Vault/Confirm.vue",
);
const fixturePage = page.replace(/\.vue$/, ".recovery-fixture.ts");
const token = "F".repeat(64);
const challenge = "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee";
const recovery =
    "This link could not confirm the Vault request. Return to Vault, check whether email is already confirmed, or request a new email and use only its newest link in the browser where you started.";
const response = (code, value = {}, headers = {}) =>
    new Response(JSON.stringify(value), {
        status: code,
        headers: { "Content-Type": "application/json", ...headers },
    });
function deferred() {
    let resolve, reject;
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
function text(node) {
    return [node.text ?? "", ...(node.children ?? []).map(text)]
        .join(" ")
        .replace(/\s+/g, " ")
        .trim();
}
function find(node, predicate) {
    if (predicate(node)) return node;
    for (const child of node.children ?? []) {
        const found = find(child, predicate);
        if (found) return found;
    }
}

test("confirmation recovery keeps rejected links inert and retries explicit", async (t) => {
    const emptyEnv = mkdtempSync(path.join(tmpdir(), "vault-confirm-env-"));
    const old = Object.fromEntries(
        [
            "window",
            "document",
            "fetch",
            "BroadcastChannel",
            "setTimeout",
            "clearTimeout",
            "setInterval",
            "clearInterval",
        ].map((key) => [key, globalThis[key]]),
    );
    const oldNow = Object.getOwnPropertyDescriptor(performance, "now");
    const events = new Map();
    globalThis.document = {
        documentElement: { lang: "en", dataset: {} },
        visibilityState: "visible",
        cookie: "",
        querySelectorAll: () => [],
        addEventListener: (key, fn) => events.set(key, fn),
        removeEventListener: (key) => events.delete(key),
    };
    globalThis.window = {
        location: { hash: "", pathname: "/vault/confirm", search: "" },
        history: {
            state: null,
            replaceState() {
                window.location.hash = "";
            },
        },
        addEventListener: (key, fn) => events.set(key, fn),
        removeEventListener: (key) => events.delete(key),
    };
    globalThis.BroadcastChannel = class {
        postMessage() {}
        close() {}
    };
    const server = await createServer({
        root,
        envDir: emptyEnv,
        configFile: false,
        resolve: { alias: { "@": path.join(root, "resources/js") } },
        server: { middlewareMode: true, hmr: false, ws: false },
        optimizeDeps: { noDiscovery: true },
        plugins: [
            {
                name: "fictional-confirmation-renderer",
                resolveId(id) {
                    if (id === "/__fictional-vault-inertia.js")
                        return "\0fictional-inertia";
                    if (id === "/__fictional-vault-unlock.js")
                        return "\0fictional-unlock";
                    if (id === fixturePage) return id;
                },
                async load(id) {
                    if (id === "\0fictional-inertia")
                        return `import { h } from "vue";
                    export const Head = () => null;
                    export const Link = { setup(_, { attrs, slots }) { return () => h("a", attrs, slots.default?.()); } };
                    export const router = { once() { return () => {}; }, replace() {} };`;
                    if (id === "\0fictional-unlock")
                        return `import { h } from "vue"; export default { setup() { return () => h("div", { "data-fictional-unlock": true }, "Next authentication step"); } };`;
                    if (id !== fixturePage) return;
                    const { descriptor, errors } = parse(
                        readFileSync(page, "utf8"),
                        { filename: page },
                    );
                    assert.deepEqual(errors, []);
                    const compiled = compileScript(descriptor, {
                        id: "confirmation-recovery",
                        inlineTemplate: true,
                    });
                    const source = compiled.content
                        .replaceAll(
                            '"@inertiajs/vue3"',
                            '"/__fictional-vault-inertia.js"',
                        )
                        .replaceAll(
                            '"../../components/VaultUnlock.vue"',
                            '"/__fictional-vault-unlock.js"',
                        );
                    return (
                        await transformWithEsbuild(source, fixturePage, {
                            loader: "ts",
                            target: "esnext",
                        })
                    ).code;
                },
            },
        ],
    });
    let security, app;
    t.after(async () => {
        app?.unmount();
        security?.clearSensitive(true);
        Object.assign(globalThis, old);
        if (oldNow) Object.defineProperty(performance, "now", oldNow);
        else delete performance.now;
        await server.close();
        rmSync(emptyEnv, { recursive: true, force: true });
    });
    security = await server.ssrLoadModule(
        "/packages/awove/vault/resources/js/security.ts",
    );
    const Confirm = (await server.ssrLoadModule(fixturePage)).default;
    let now = 0,
        serial = 0,
        timerId = 0;
    const timers = new Map();
    Object.defineProperty(performance, "now", {
        configurable: true,
        value: () => now,
    });
    globalThis.setTimeout = (fn, delay) => {
        const id = ++timerId;
        timers.set(id, { fn, due: now + delay, repeat: 0 });
        return id;
    };
    globalThis.setInterval = (fn, delay) => {
        const id = ++timerId;
        timers.set(id, { fn, due: now + delay, repeat: delay });
        return id;
    };
    globalThis.clearTimeout = globalThis.clearInterval = (id) =>
        timers.delete(id);
    const renderer = createRenderer({
        createElement: (type) => ({ type, props: {}, children: [] }),
        createText: (text) => ({ text }),
        createComment: () => ({}),
        setText: (node, value) => (node.text = value),
        setElementText(node, value) {
            node.text = value;
            node.children = [];
        },
        parentNode: (node) => node.parent,
        nextSibling(node) {
            const siblings = node.parent?.children ?? [];
            return siblings[siblings.indexOf(node) + 1] ?? null;
        },
        patchProp(node, key, _old, value) {
            node.props[key] = value;
        },
        insert(node, parent, anchor) {
            if (node.parent) {
                const oldChildren = node.parent.children;
                oldChildren.splice(oldChildren.indexOf(node), 1);
            }
            node.parent = parent;
            const index = anchor ? parent.children.indexOf(anchor) : -1;
            parent.children.splice(
                index < 0 ? parent.children.length : index,
                0,
                node,
            );
        },
        remove(node) {
            const siblings = node.parent?.children;
            if (siblings) siblings.splice(siblings.indexOf(node), 1);
        },
    });
    const locked = () => ({
        auth_mode: "email_riddle",
        enrolled: true,
        approved: true,
        unlocked: false,
        issued_at: null,
        expires_at: null,
        server_now: "2026-01-01T00:00:00Z",
        step: "email",
        challenge_id: challenge,
        dev_question_mode: false,
        question: null,
        can_admin: true,
    });
    function freshGrant() {
        const issued = Date.UTC(2026, 0, 1) + ++serial * 1000000;
        const grant = {
            ...locked(),
            unlocked: true,
            issued_at: new Date(issued).toISOString(),
            expires_at: new Date(issued + 300000).toISOString(),
            server_now: new Date(issued).toISOString(),
        };
        security.adoptStatus(grant);
        return grant;
    }
    async function advance(milliseconds) {
        now += milliseconds;
        for (const [id, timer] of [...timers]) {
            if (!timers.has(id) || timer.due > now) continue;
            if (timer.repeat)
                timer.due +=
                    (Math.floor((now - timer.due) / timer.repeat) + 1) *
                    timer.repeat;
            else timers.delete(id);
            timer.fn();
        }
        await settled();
    }
    async function mount(emailReply) {
        app?.unmount();
        app = undefined;
        security.clearSensitive(true);
        now = 0;
        const calls = [];
        globalThis.fetch = async (url, options = {}) => {
            const method = options.method ?? "GET";
            calls.push({ url, method, body: options.body });
            if (url === "/vault/api/auth/status" && method === "GET")
                return response(200, locked());
            assert.equal(
                url,
                "/vault/api/auth/email",
                "no resend, factor, unlock or other endpoint may be called",
            );
            assert.equal(method, "POST");
            return emailReply();
        };
        window.location.hash = `#token=${token}&challenge=${challenge}`;
        const tree = { children: [] };
        app = renderer.createApp(Confirm);
        app.mount(tree);
        await settled();
        assert.equal(
            window.location.hash,
            "",
            "the sensitive fragment is removed on mount",
        );
        const button = () => find(tree, (node) => node.type === "button");
        const posts = () => calls.filter((call) => call.method === "POST");
        return { tree, button, posts, click: () => button().props.onClick() };
    }

    await t.test(
        "422 consumes only the local rejected link and repeated clicks cannot submit it",
        async () => {
            const view = await mount(() =>
                response(422, {
                    message: "Check the vault form.",
                    errors: { token: ["Fictional provider detail"] },
                }),
            );
            await view.click();
            await settled();
            assert.equal(view.posts().length, 1);
            assert.deepEqual(JSON.parse(view.posts()[0].body), {
                challenge_id: challenge,
                token,
            });
            assert.equal(view.button().props.disabled, true);
            assert.ok(text(view.tree).includes(recovery));
            assert.equal(
                text(view.tree).includes("Fictional provider detail"),
                false,
            );
            assert.equal(text(view.tree).includes(token), false);
            await view.click();
            await advance(60000);
            assert.equal(
                view.posts().length,
                1,
                "neither retries nor a new email are automatic",
            );
            assert.equal(security.isUnlocked(), false);
        },
    );

    await t.test(
        "429 keeps the link but waits monotonically for a manual retry",
        async () => {
            let attempts = 0;
            const view = await mount(() =>
                ++attempts === 1
                    ? response(429, {}, { "Retry-After": "2" })
                    : response(200, { ...locked(), step: "riddle" }),
            );
            await view.click();
            await settled();
            assert.equal(view.button().props.disabled, true);
            assert.ok(text(view.tree).includes("Try again in 2 seconds."));
            await view.click();
            await advance(1000);
            assert.equal(view.posts().length, 1);
            assert.ok(text(view.tree).includes("Try again in 1 seconds."));
            await advance(1000);
            assert.equal(view.button().props.disabled, false);
            assert.equal(
                view.posts().length,
                1,
                "cooldown expiry never submits automatically",
            );
            await view.click();
            await settled();
            assert.equal(view.posts().length, 2);
            assert.equal(
                view.posts()[0].body,
                view.posts()[1].body,
                "only the retained local link is retried",
            );
            assert.ok(
                text(view.tree).includes(
                    "Email confirmed. Enter the Vault passphrase to unlock it.",
                ),
            );
            assert.equal(
                security.isUnlocked(),
                false,
                "confirming email alone never grants Vault access",
            );
        },
    );

    await t.test(
        "missing Retry-After uses a bounded sixty-second manual cooldown",
        async () => {
            const view = await mount(() => response(429));
            await view.click();
            await settled();
            assert.ok(text(view.tree).includes("Try again in 60 seconds."));
            await advance(59999);
            assert.equal(view.button().props.disabled, true);
            await advance(1);
            assert.equal(view.button().props.disabled, false);
            assert.equal(view.posts().length, 1);
        },
    );

    await t.test(
        "the handler rejects duplicate clicks while an actual response is pending",
        async () => {
            const pending = deferred();
            const view = await mount(() => pending.promise);
            const first = view.click();
            await view.click();
            await settled();
            assert.equal(view.posts().length, 1);
            assert.equal(view.button().props.disabled, true);
            assert.equal(text(view.tree).includes("Email confirmed."), false);
            pending.resolve(response(200, { ...locked(), step: "riddle" }));
            await first;
            await settled();
            assert.equal(view.posts().length, 1);
            assert.ok(text(view.tree).includes("Email confirmed."));
        },
    );

    await t.test(
        "a network failure leaves only a manual retry and does not fabricate confirmation",
        async () => {
            let attempts = 0;
            const view = await mount(() => {
                if (++attempts === 1)
                    throw new TypeError("Fictional offline transport");
                return response(200, { ...locked(), step: "riddle" });
            });
            await view.click();
            await settled();
            assert.equal(view.button().props.disabled, false);
            assert.ok(
                text(view.tree).includes(
                    "The confirmation could not be completed.",
                ),
            );
            assert.equal(text(view.tree).includes("Email confirmed."), false);
            await advance(20000);
            assert.equal(view.posts().length, 1);
            await view.click();
            await settled();
            assert.equal(view.posts().length, 2);
            assert.ok(text(view.tree).includes("Email confirmed."));
            assert.equal(security.isUnlocked(), false);
        },
    );

    for (const code of [403, 419, 503])
        await t.test(
            `current ${code} security rejection remains visible after token cleanup`,
            async () => {
                const message = "Unlock the Vault before continuing.";
                const view = await mount(() => response(code, { message }));
                await view.click();
                await settled();
                assert.equal(view.button().props.disabled, true);
                assert.ok(text(view.tree).includes(message));
                await view.click();
                await advance(1000);
                assert.equal(view.posts().length, 1);
                assert.equal(security.isUnlocked(), false);
            },
        );

    for (const lateCode of [200, 422, 429])
        await t.test(
            `expired grant cleanup ignores a late ${lateCode} confirmation response`,
            async () => {
                const pending = deferred();
                const view = await mount(() => pending.promise);
                const grant = freshGrant();
                assert.equal(security.isUnlocked(), true);
                const first = view.click();
                await advance(300000);
                assert.equal(security.isUnlocked(), false);
                pending.resolve(
                    response(lateCode, lateCode === 200 ? grant : {}, {
                        "Retry-After": "1",
                    }),
                );
                await first;
                await settled();
                assert.equal(view.button().props.disabled, true);
                assert.equal(
                    text(view.tree).includes("Email confirmed."),
                    false,
                );
                assert.equal(text(view.tree).includes(recovery), false);
                assert.equal(text(view.tree).includes("Try again in"), false);
                await view.click();
                await advance(1000);
                assert.equal(view.posts().length, 1);
                assert.equal(
                    security.isUnlocked(),
                    false,
                    "a late reply cannot refresh the expired 300-second window",
                );
            },
        );

    await t.test(
        "Retry-After is accepted only for 429 and exact bounded integer seconds",
        async () => {
            app.unmount();
            app = undefined;
            const cases = [
                [429, "1", 1],
                [429, "900", 900],
                [429, "0", undefined],
                [429, "901", undefined],
                [429, "01", undefined],
                [429, "1.5", undefined],
                [429, "-1", undefined],
                [429, "Wed, 21 Oct 2026 07:28:00 GMT", undefined],
                [422, "30", undefined],
                [503, "30", undefined],
            ];
            for (const [code, header, expected] of cases) {
                globalThis.fetch = async () =>
                    response(code, {}, { "Retry-After": header });
                await assert.rejects(
                    security.request("/vault/api/auth/email", "POST", {}),
                    (error) => {
                        assert.ok(error instanceof security.VaultRequestError);
                        assert.equal(error.code, code);
                        assert.equal(error.retryAfterSeconds, expected);
                        return true;
                    },
                );
            }
        },
    );
});
