// Serve-only fictional fixture. No browser launch, real environment, source or database.
import { createServer } from "vite";
import vue from "@vitejs/plugin-vue";
import { mkdtempSync, realpathSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
const root = fileURLToPath(new URL("../..", import.meta.url));
const envDir = mkdtempSync(path.join(tmpdir(), "vault-review-env-"));
const virtual = "\0virtual:vault-review";
const state = {
    issued: Date.now(),
    expired: false,
    delay: false,
    reads: 0,
    exports: 0,
};
const pending = [];
const metadata = {
    id: 8,
    event_id: "fictional-event",
    event: "change_column_value",
    original_actor_id: "-4",
    original_time: "17642670111234567",
    retained_at: "2026-01-01T00:00:00Z",
};
const original = {
    originals: {
        metadata: { id: "fictional-event" },
        data: '  FICTIONAL-ONLY\0 {"bigint":12345678901234567890} <script>fictional</script>\n',
    },
};
const json = (r, body, status = 200) => {
    r.statusCode = status;
    r.setHeader("Content-Type", "application/json");
    r.setHeader("Cache-Control", "no-store");
    r.end(JSON.stringify(body));
};
const auth = () => ({
    enrolled: true,
    approved: true,
    unlocked: !state.expired,
    issued_at: new Date(state.issued).toISOString(),
    expires_at: new Date(state.issued + 300000).toISOString(),
    server_now: new Date(
        state.expired ? state.issued + 300001 : Date.now(),
    ).toISOString(),
    step: "email_start",
    challenge_id: null,
    dev_question_mode: false,
    question: null,
    can_admin: true,
});
let server;
server = await createServer({
    root,
    envDir,
    configFile: false,
    resolve: { alias: { "@": path.join(root, "resources/js") } },
    plugins: [
        vue(),
        {
            name: "fictional-vault-review",
            resolveId(id) {
                if (id === "virtual:vault-review") return virtual;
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
                    return `import {createApp,h} from 'vue';import Review from '/packages/awove/vault/resources/js/components/VaultSourceHistory.vue';import {useVaultSecurity,refreshStatus} from '/packages/awove/vault/resources/js/security.ts';import 'tailwindcss/preflight.css';import '@fontsource/roboto/400.css';import '@fontsource/roboto/500.css';import '@fontsource/noto-sans-hebrew/400.css';import '@fontsource/noto-sans-hebrew/500.css';import '/packages/awove/crm-core/resources/css/tokens.css';import '/packages/awove/crm-core/resources/css/components.css';import '/packages/awove/crm-core/resources/css/core.css';window.fixtureRefreshAuth=refreshStatus;createApp({setup(){useVaultSecurity(()=>{});return()=>h(Review)}}).mount('#app');`;
            },
            configureServer(vite) {
                vite.middlewares.use(async (req, res, next) => {
                    const url = new URL(req.url, "http://localhost");
                    if (url.pathname === "/fixture/control") {
                        const action = url.searchParams.get("action");
                        if (action === "expire") state.expired = true;
                        else if (action === "unlock") {
                            state.expired = false;
                            state.issued = Math.max(
                                Date.now(),
                                state.issued + 1,
                            );
                        } else if (action === "delay") state.delay = true;
                        else if (action === "release") {
                            for (const response of pending.splice(0))
                                json(response, original);
                        } else return json(res, {}, 400);
                        return json(res, { ok: true });
                    }
                    if (url.pathname === "/vault/api/auth/status")
                        return json(res, auth());
                    if (url.pathname.startsWith("/vault/api/")) {
                        if (state.expired)
                            return json(
                                res,
                                { message: "Fictional locked grant" },
                                423,
                            );
                        if (
                            url.pathname === "/vault/api/source-history" &&
                            req.method === "GET"
                        )
                            return json(res, {
                                items: [metadata],
                                next_cursor: null,
                            });
                        if (
                            url.pathname ===
                                "/vault/api/source-history/8/entry" &&
                            req.method === "POST"
                        ) {
                            state.reads++;
                            if (state.delay) {
                                state.delay = false;
                                pending.push(res);
                                return;
                            }
                            return json(res, original);
                        }
                        if (
                            url.pathname ===
                                "/vault/api/source-history/8/export" &&
                            req.method === "POST"
                        ) {
                            state.exports++;
                            res.setHeader(
                                "Content-Disposition",
                                'attachment; filename="fictional-source-activity.json"',
                            );
                            return json(res, original);
                        }
                        return json(res, {}, 404);
                    }
                    if (url.pathname !== "/ui-harness") return next();
                    const he = url.searchParams.get("locale") === "he";
                    const html = `<!doctype html><html lang="${he ? "he" : "en"}" dir="${he ? "rtl" : "ltr"}" data-crm-theme="green"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body class="crm-auth"><main class="crm-flow" style="padding:16px"><section class="crm-card crm-flow"><h1>Fictional review fixture</h1><p>No source, database, credentials or production.</p><div class="crm-form-action">${[
                        ["expire", "Expire fictional grant"],
                        ["unlock", "New fictional grant"],
                        ["delay", "Delay next reveal"],
                        ["release", "Release delayed reveal"],
                    ]
                        .map(
                            ([a, label]) =>
                                `<button class="crm-secondary" data-action="${a}">${label}</button>`,
                        )
                        .join(
                            "",
                        )}</div></section><div id="app"></div></main><script type="module" src="/@id/__x00__virtual:vault-review"></script><script>document.addEventListener('click',async e=>{const b=e.target.closest('[data-action]');if(!b)return;await fetch('/fixture/control?action='+b.dataset.action,{method:'POST'});if(['expire','unlock'].includes(b.dataset.action))await window.fixtureRefreshAuth();});</script></body></html>`;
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
        source_calls: 0,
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
