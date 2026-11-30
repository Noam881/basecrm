// Serve-only fictional Vue fixture. Browsers are opened/interacted with through Cua, never this script.
import { createServer } from "vite";
import vue from "@vitejs/plugin-vue";
import { randomUUID } from "node:crypto";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../..", import.meta.url));
const envDir = mkdtempSync(path.join(tmpdir(), "vault-fictional-env-"));
const virtual = "\0virtual:vault-loop-fixture";
const state = {
    issued: Date.now(),
    expired: false,
    failure: "network_error",
    readiness: false,
    loseAck: false,
    delay: false,
    items: 0,
    files: 0,
    docs: 0,
    calls: [],
    pending: { items: null, files: null, docs: null },
};
const verified = { items: new Set(), files: new Set(), docs: new Set() };
const waiting = [];
const json = (response, body, status = 200) => {
    response.statusCode = status;
    response.setHeader("Content-Type", "application/json");
    response.setHeader("Cache-Control", "no-store");
    response.end(JSON.stringify(body));
};
const auth = () => ({
    auth_mode: "email_riddle",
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
    question: null,
    dev_question_mode: false,
    can_admin: true,
});
const progress = (docs = false) =>
    docs
        ? {
              total: 3,
              accepted: state.docs,
              eligible: 3 - state.docs,
              pending_request_key: state.pending.docs,
              source_configured: true,
          }
        : {
              total: 20,
              accepted: state.items,
              pending_request_key: state.pending.items,
              binary_assets_pending: 10 - state.files,
              workdocs_pending: 3 - state.docs,
              source_configured: true,
              file_scope_ready: true,
              file_total: 10,
              files_accepted: state.files,
              files_eligible: 10 - state.files,
              pending_file_request_key: state.pending.files,
              migration_complete: false,
          };
let server;
server = await createServer({
    root,
    envDir,
    configFile: false,
    plugins: [
        vue(),
        {
            name: "fictional-vault-loop",
            resolveId(id) {
                if (id === "virtual:vault-loop-fixture") return virtual;
            },
            load(id) {
                if (id !== virtual) return;
                return `import {createApp,h} from 'vue';
                import Import from '/packages/awove/vault/resources/js/components/VaultMondayImport.vue';
                import Docs from '/packages/awove/vault/resources/js/components/VaultMondayWorkdocs.vue';
                import {useVaultSecurity,refreshStatus} from '/packages/awove/vault/resources/js/security.ts';
                import '/packages/awove/crm-core/resources/css/tokens.css';
                import '/packages/awove/crm-core/resources/css/components.css';
                import '/packages/awove/crm-core/resources/css/core.css';
                window.fixtureRefreshAuth=refreshStatus;
                createApp({setup(){const s=useVaultSecurity(()=>{});return()=>h('div',{class:'crm-flow'},[
                    h('p',{id:'fixture-window'},'Fictional grant: '+(s.unlocked.value?'unlocked':'locked')+'; remaining '+s.remaining.value+' seconds'),h(Import),h(Docs)]);}}).mount('#app');`;
            },
            configureServer(vite) {
                vite.middlewares.use(async (request, response, next) => {
                    const url = new URL(request.url, "http://localhost");
                    if (url.pathname === "/fixture/stats")
                        return json(response, {
                            ...state,
                            verified: undefined,
                            source_calls: 0,
                        });
                    if (url.pathname === "/fixture/control") {
                        const action = url.searchParams.get("action");
                        if (action === "source-ok") state.failure = null;
                        else if (action === "source-502")
                            state.failure = "network_error";
                        else if (action === "source-422")
                            state.failure = "source_mismatch";
                        else if (action === "source-429")
                            state.failure = "rate_limited";
                        else if (action === "readiness-503")
                            state.readiness = true;
                        else if (action === "lose-ack") {
                            state.failure = null;
                            state.loseAck = true;
                        } else if (action === "expire") state.expired = true;
                        else if (action === "new-grant") {
                            state.expired = false;
                            state.readiness = false;
                            state.issued = Math.max(
                                Date.now(),
                                state.issued + 1,
                            );
                        } else if (action === "delay-status")
                            state.delay = true;
                        else if (action === "release-status") {
                            for (const r of waiting.splice(0))
                                json(r.response, r.snapshot);
                        } else if (action === "other-pending")
                            state.pending.items = randomUUID();
                        else
                            return json(
                                response,
                                { error: "fixture_action_not_allowed" },
                                400,
                            );
                        return json(response, { ok: true });
                    }
                    if (url.pathname === "/vault/api/auth/status")
                        return json(response, auth());
                    if (url.pathname.startsWith("/vault/api/")) {
                        if (state.expired)
                            return json(
                                response,
                                { message: "Fictional expired Vault grant" },
                                423,
                            );
                        const docs = url.pathname.includes("workdocs");
                        if (request.method === "GET") {
                            const snapshot = progress(docs);
                            if (state.delay) {
                                state.delay = false;
                                waiting.push({ response, snapshot });
                                return;
                            }
                            return json(response, snapshot);
                        }
                        const phase = docs
                            ? "docs"
                            : url.pathname.endsWith("next-file")
                              ? "files"
                              : "items";
                        let bytes = "";
                        for await (const chunk of request) {
                            bytes += chunk;
                            if (bytes.length > 1024)
                                return json(response, {}, 413);
                        }
                        const key = JSON.parse(bytes).request_key;
                        if (
                            typeof key !== "string" ||
                            !/^[a-f0-9-]{36}$/i.test(key)
                        )
                            return json(response, {}, 422);
                        state.calls.push({ phase, key });
                        if (state.readiness)
                            return json(
                                response,
                                {
                                    message:
                                        "Fictional Vault readiness failure",
                                },
                                503,
                            );
                        if (state.failure) {
                            state.pending[phase] = key;
                            const validation =
                                state.failure === "source_mismatch";
                            return json(
                                response,
                                {
                                    message:
                                        "Fictional upstream diagnostic must never be displayed.",
                                    import_error: {
                                        phase: validation
                                            ? "source_validation"
                                            : "source_query",
                                        category: state.failure,
                                    },
                                },
                                validation
                                    ? 422
                                    : state.failure === "rate_limited"
                                      ? 429
                                      : 502,
                            );
                        }
                        if (!verified[phase].has(key)) {
                            verified[phase].add(key);
                            state[phase]++;
                        }
                        state.pending[phase] = null;
                        if (state.loseAck) {
                            state.loseAck = false;
                            // Headers were received, but no usable acknowledgement arrived.
                            // A socket destroy before headers may be transparently retried by
                            // the browser transport and would not exercise the app's catch.
                            response.statusCode = 200;
                            response.setHeader(
                                "Content-Type",
                                "application/json",
                            );
                            response.setHeader("Cache-Control", "no-store");
                            response.end("{");
                            return;
                        }
                        return json(response, {
                            state: "verified",
                            ...progress(docs),
                        });
                    }
                    if (url.pathname !== "/ui-harness") return next();
                    const he = url.searchParams.has("he");
                    const actions = [
                        ["source-502", "Source unavailable (502)"],
                        ["source-422", "Source mismatch (422)"],
                        ["source-429", "Source rate limit (429)"],
                        ["source-ok", "Source restored"],
                        ["readiness-503", "Vault readiness unavailable (503)"],
                        ["lose-ack", "Accept then lose acknowledgement"],
                        ["delay-status", "Delay next progress response"],
                        ["release-status", "Release stale progress response"],
                        [
                            "other-pending",
                            "Other authoritative pending request",
                        ],
                        ["expire", "Expire fictional server grant"],
                        ["new-grant", "New fictional server grant"],
                    ];
                    const html = `<!doctype html><html lang="${he ? "he" : "en"}" dir="${he ? "rtl" : "ltr"}" data-crm-theme="green"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><main class="crm-flow" style="padding:16px"><section class="crm-card crm-flow"><h1>Fictional Vault import fixture</h1><p>No source, database, email or production connection.</p><div class="crm-form-action">${actions.map(([id, label]) => `<button class="crm-secondary" data-action="${id}">${label}</button>`).join("")}</div><pre id="fixture-stats"></pre></section><div id="app"></div></main><script type="module" src="/@id/__x00__virtual:vault-loop-fixture"></script><script>document.addEventListener('click',async e=>{const b=e.target.closest('[data-action]');if(!b)return;await fetch('/fixture/control?action='+b.dataset.action,{method:'POST'});if(['expire','new-grant'].includes(b.dataset.action))await window.fixtureRefreshAuth();});setInterval(async()=>{document.querySelector('#fixture-stats').textContent=JSON.stringify(await(await fetch('/fixture/stats')).json(),null,2)},500);</script></body></html>`;
                    response.setHeader("Content-Type", "text/html");
                    response.end(
                        await vite.transformIndexHtml(request.url, html),
                    );
                });
            },
        },
    ],
    resolve: { alias: { "@": path.join(root, "resources/js") } },
    server: { host: "127.0.0.1", port: 0, hmr: false },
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
