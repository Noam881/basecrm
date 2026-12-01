// Serve-only fictional fixture. No Source, provider, credentials, environment or database.
import { createServer } from "vite";
import vue from "@vitejs/plugin-vue";
import { mkdtempSync, realpathSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
const root = fileURLToPath(new URL("../..", import.meta.url));
const envDir = mkdtempSync(path.join(tmpdir(), "vault-activity-env-"));
const virtual = "\0virtual:vault-activity-import";
const state = {
    issued: Date.now(),
    expired: false,
    short: false,
    delay: false,
    failure: false,
    posts: 0,
    accepted: 0,
    pendingKey: null,
};
const retained = new Map();
const pending = [];
const json = (r, body, status = 200) => {
    r.statusCode = status;
    r.setHeader("Content-Type", "application/json");
    r.setHeader("Cache-Control", "no-store");
    r.end(JSON.stringify(body));
};
const status = () => ({
    total: 250,
    accepted: state.accepted,
    pending: 250 - state.accepted,
    blocked: 0,
    pending_request_key: state.pendingKey,
    source_configured: true,
    minimum_remaining_seconds: 45,
    maximum_per_request: 100,
    migration_complete: false,
});
const auth = () => ({
    enrolled: true,
    approved: true,
    unlocked: !state.expired,
    issued_at: new Date(state.issued).toISOString(),
    expires_at: new Date(state.issued + 300000).toISOString(),
    server_now: new Date(
        state.expired
            ? state.issued + 300001
            : state.short
              ? state.issued + 260000
              : Date.now(),
    ).toISOString(),
    step: "email_start",
    challenge_id: null,
    dev_question_mode: false,
    question: null,
    can_admin: true,
});
function settle(res, key) {
    const replayed = retained.has(key);
    const accepted = replayed
        ? retained.get(key)
        : Math.min(100, 250 - state.accepted);
    if (!replayed) {
        state.accepted += accepted;
        retained.set(key, accepted);
    }
    state.pendingKey = null;
    json(res, {
        ...status(),
        state: state.accepted === 250 ? "complete" : "verified",
        accepted_in_request: accepted,
        replayed,
    });
}
const server = await createServer({
    root,
    envDir,
    configFile: false,
    cacheDir: path.join(envDir, "cache"),
    resolve: { alias: { "@": path.join(root, "resources/js") } },
    plugins: [
        vue(),
        {
            name: "fictional-vault-activity-import",
            resolveId(id) {
                if (id === "virtual:vault-activity-import") return virtual;
            },
            transform(code, id) {
                if (id.endsWith("/resources/js/lib/i18n.ts"))
                    return code.replace(
                        "../../../vendor/awove/*/resources/lang/he.json",
                        "../../../packages/awove/*/resources/lang/he.json",
                    );
            },
            load(id) {
                if (id === virtual)
                    return `import {createApp,h} from 'vue';import Import from '/packages/awove/vault/resources/js/components/VaultMondaySourceActivity.vue';import {refreshStatus} from '/packages/awove/vault/resources/js/security.ts';import 'tailwindcss/preflight.css';import '@fontsource/roboto/400.css';import '@fontsource/roboto/500.css';import '@fontsource/noto-sans-hebrew/400.css';import '@fontsource/noto-sans-hebrew/500.css';import '/packages/awove/crm-core/resources/css/tokens.css';import '/packages/awove/crm-core/resources/css/components.css';import '/packages/awove/crm-core/resources/css/core.css';window.fixtureRefreshAuth=refreshStatus;createApp({render:()=>h(Import)}).mount('#app');`;
            },
            configureServer(vite) {
                vite.middlewares.use(async (req, res, next) => {
                    const url = new URL(req.url, "http://localhost");
                    if (url.pathname === "/fixture/state")
                        return json(res, {
                            posts: state.posts,
                            accepted: state.accepted,
                            delayed: pending.length,
                        });
                    if (url.pathname === "/fixture/control") {
                        const action = url.searchParams.get("action");
                        if (action === "expire") state.expired = true;
                        else if (action === "unlock") {
                            state.expired = false;
                            state.short = false;
                            state.issued = Math.max(
                                Date.now(),
                                state.issued + 1,
                            );
                        } else if (action === "short") state.short = true;
                        else if (action === "delay") state.delay = true;
                        else if (action === "failure") state.failure = true;
                        else if (action === "release")
                            for (const [response, key] of pending.splice(0))
                                settle(response, key);
                        else return json(res, {}, 400);
                        return json(res, { ok: true });
                    }
                    if (url.pathname === "/vault/api/auth/status")
                        return json(res, auth());
                    if (url.pathname.startsWith("/vault/api/")) {
                        if (state.expired)
                            return json(
                                res,
                                { message: "Fictional expired grant" },
                                423,
                            );
                        if (
                            url.pathname ===
                                "/vault/api/imports/monday/activity" &&
                            req.method === "GET"
                        )
                            return json(res, status());
                        if (
                            url.pathname ===
                                "/vault/api/imports/monday/activity/next" &&
                            req.method === "POST"
                        ) {
                            const chunks = [];
                            let bytes = 0;
                            for await (const chunk of req) {
                                bytes += chunk.length;
                                if (bytes > 256) return json(res, {}, 413);
                                chunks.push(chunk);
                            }
                            let input;
                            try {
                                input = JSON.parse(
                                    Buffer.concat(chunks).toString(),
                                );
                            } catch {
                                return json(res, {}, 422);
                            }
                            if (
                                !input ||
                                Object.keys(input).length !== 1 ||
                                typeof input.request_key !== "string" ||
                                !/^[a-f0-9-]{36}$/i.test(input.request_key)
                            )
                                return json(res, {}, 422);
                            state.posts++;
                            state.pendingKey = input.request_key;
                            if (state.failure) {
                                state.failure = false;
                                return json(
                                    res,
                                    {
                                        import_error: {
                                            phase: "source_query",
                                            category: "network_error",
                                        },
                                    },
                                    502,
                                );
                            }
                            if (state.delay) {
                                state.delay = false;
                                pending.push([res, input.request_key]);
                                return;
                            }
                            return settle(res, input.request_key);
                        }
                        return json(res, {}, 404);
                    }
                    if (url.pathname !== "/ui-harness") return next();
                    const he = url.searchParams.get("locale") === "he";
                    const controls = [
                        ["expire", "Expire fictional grant"],
                        ["unlock", "New fictional grant"],
                        ["short", "Leave40 seconds"],
                        ["delay", "Delay next request"],
                        ["release", "Release current request"],
                        ["failure", "Fail next request"],
                    ];
                    const html = `<!doctype html><html lang="${he ? "he" : "en"}" dir="${he ? "rtl" : "ltr"}" data-crm-theme="green"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body class="crm-auth"><main class="crm-flow" style="padding:16px"><section class="crm-card crm-flow"><h1>Fictional import fixture</h1><p>No Source, credentials, database or production.</p><div class="crm-form-action">${controls.map(([a, label]) => `<button class="crm-secondary" data-action="${a}">${label}</button>`).join("")}</div></section><div id="app"></div></main><script type="module" src="/@id/__x00__virtual:vault-activity-import"></script><script>document.addEventListener('click',async e=>{const b=e.target.closest('[data-action]');if(!b)return;await fetch('/fixture/control?action='+b.dataset.action,{method:'POST'});if(['expire','unlock','short'].includes(b.dataset.action))await window.fixtureRefreshAuth();});</script></body></html>`;
                    res.setHeader("Content-Type", "text/html");
                    res.end(await vite.transformIndexHtml(req.url, html));
                });
            },
        },
    ],
    server: {
        host: "127.0.0.1",
        port: 0,
        hmr: false,
        fs: {
            allow: [
                root,
                realpathSync(path.join(root, "node_modules/@fontsource")),
            ],
        },
    },
});
await server.listen();
console.log(
    JSON.stringify({
        fixture_url: `http://127.0.0.1:${server.httpServer.address().port}/ui-harness`,
        Source_calls: 0,
        browser_launched: false,
    }),
);
const close = async () => {
    await server.close();
    rmSync(envDir, { recursive: true, force: true });
    process.exit(0);
};
process.on("SIGINT", close);
process.on("SIGTERM", close);
