// Serve-only actual Vue fixture. All API responses are fictional; no browser driver, Laravel, DB, mail or Source.
import { createServer } from "vite";
import vue from "@vitejs/plugin-vue";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
if (!process.argv.includes("--serve"))
    throw new Error("Use --serve, then inspect the local fixture through CUA.");
const root = fileURLToPath(new URL("../..", import.meta.url));
const envDir = mkdtempSync(path.join(tmpdir(), "vault-board-ui-"));
const fixtureTemplate =
    '<div class="crm-flow"><section class="crm-card crm-flow"><h1>Fictional board-discussion fixture</h1><p role="status">{{notice}}</p><div class="crm-form-action"><button class="crm-secondary" @click="choose(\'source\')">Next: Source 502</button><button class="crm-secondary" @click="choose(\'auth\')">Next: readiness 503</button><button class="crm-secondary" @click="choose(\'lost\')">Accept then lose acknowledgement</button><button class="crm-secondary" @click="choose(\'hold\')">Hold next acknowledgement</button><button class="crm-secondary" @click="deliver">Deliver acknowledgement</button><button class="crm-secondary" @click="lock">Lock</button><button class="crm-secondary" @click="grant()">New unlock</button><button class="crm-secondary" @click="grant(85)">85-second window</button></div><p>Explicit POST calls: {{calls.length}}</p><pre dir="ltr">{{calls.join(String.fromCharCode(10))}}</pre></section><Import @imported="history?.refreshMetadata()"/><History ref="history"/></div>';
const virtual = "\0virtual:vault-board-ui";
const server = await createServer({
    root,
    envDir,
    configFile: false,
    cacheDir: path.join(envDir, "cache"),
    resolve: {
        alias: [
            {
                find: /^vue$/,
                replacement: path.join(
                    root,
                    "node_modules/vue/dist/vue.esm-bundler.js",
                ),
            },
            { find: "@", replacement: path.join(root, "resources/js") },
        ],
    },
    plugins: [
        vue(),
        {
            name: "fictional-board-ui",
            enforce: "pre",
            transform(code, id) {
                if (id === path.join(root, "resources/js/lib/i18n.ts"))
                    return code.replace(
                        "../../../vendor/awove/*/resources/lang/he.json",
                        "../../../packages/awove/*/resources/lang/he.json",
                    );
            },
            resolveId(id) {
                if (id === "virtual:vault-board-ui") return virtual;
            },
            load(id) {
                if (id !== virtual) return;
                return `
 import 'tailwindcss/preflight.css';
 import '@fontsource/roboto/400.css';
 import '@fontsource/roboto/500.css';
 import '@fontsource/roboto/700.css';
 import '@fontsource/noto-sans-hebrew/400.css';
 import '@fontsource/noto-sans-hebrew/500.css';
 import '@fontsource/noto-sans-hebrew/700.css';
 import {createApp,ref} from 'vue';
 import Import from '/packages/awove/vault/resources/js/components/VaultMondayBoards.vue';
 import History from '/packages/awove/vault/resources/js/components/VaultBoardHistory.vue';
 import * as security from '/packages/awove/vault/resources/js/security.ts';
 import '/packages/awove/crm-core/resources/css/tokens.css';
 import '/packages/awove/crm-core/resources/css/components.css';
 import '/packages/awove/crm-core/resources/css/core.css';
 let threads=0,assets=0,mode='success',grantIndex=0,issued,expires,held=null;
 const calls=ref([]),history=ref(null),notice=ref('Fictional API only');
 const key=(i)=>'00000000-0000-4000-8000-'+String(i).padStart(12,'0');
 const status=()=>({enrolled:true,approved:true,unlocked:true,issued_at:new Date(issued).toISOString(),expires_at:new Date(expires).toISOString(),server_now:new Date().toISOString(),step:'email_start',challenge_id:null,dev_question_mode:false,question:null,can_admin:true});
 const grant=(seconds=300)=>{issued=Date.now()+ ++grantIndex;expires=issued+seconds*1000;security.adoptStatus(status());notice.value='New fictional unlock'};
 const progress=()=>({threads_total:2,threads_accepted:threads,asset_total:3,assets_accepted:assets,pending_thread_request_key:threads<2?key(threads+1):null,pending_asset_request_key:assets<3?key(assets+3):null,reconciliation_required:false,source_configured:true,minimum_remaining_seconds:85,migration_complete:false});
 const json=(data,status=200)=>new Response(JSON.stringify(data),{status,headers:{'Content-Type':'application/json'}});
 const meta=(i)=>({mapping_id:42+i,board_id:'12345678901234567',post_id:String(22345678901234567n+BigInt(i)),reply_count:1,asset_count:i===0?2:1});
 const original=(id,ids=[])=>({id,body:'Fictional <b>literal</b> board note\\nOriginal spacing  \\u0000',creator_id:'-4',creator_name:'Fictional writer',created_at:'2023-02-01',updated_at:null,assets:ids.map(id=>({id}))});
 const entry=(i)=>{const m=meta(i),reply='4444444444444444'+String(i),postAssets=i===0?['33333333333333333']:['33333333333333334'];return {kind:'board-thread',source:{board_id:m.board_id,post_id:m.post_id},originals:{board_id:m.board_id,post:{...original(m.post_id,postAssets),item_id:null,replies:[{...original(reply,i===0?['55555555555555555']:[]),parent_id:m.post_id}]}},assets:[...(assets>=1&&i===0?[{transfer_id:key(30),reply_id:null,source_index:0}]:[]),...(assets>=2&&i===0?[{transfer_id:key(31),reply_id:reply,source_index:0}]:[]),...(assets>=3&&i===1?[{transfer_id:key(32),reply_id:null,source_index:0}]:[])]}};
 const realFetch=window.fetch.bind(window);
 window.fetch=async(input,options={})=>{const url=String(input);if(!url.startsWith('/vault/api/'))return realFetch(input,options);if(url==='/vault/api/auth/status')return json(status());if(url==='/vault/api/imports/monday/boards')return json(progress());if(url==='/vault/api/board-history')return json({entries:Array.from({length:threads},(_,i)=>meta(i)),next_after:null});
  if(url.endsWith('/next')){const phase=url.includes('/threads/')?'threads':'assets',k=JSON.parse(options.body).request_key;calls.value.push(phase+': '+k);if(mode==='source'){mode='success';return json({message:'FICTIONAL raw error never displayed',import_error:{phase:'source_query',category:'network_error'}},502);}if(mode==='auth'){mode='success';return json({message:'Fictional readiness error'},503);}const index=Number(k.slice(-12));let replayed;if(phase==='threads'){replayed=index<=threads;if(!replayed){if(index!==threads+1)return json({},409);threads++;}}else{replayed=index-2<=assets;if(!replayed){if(index!==assets+3||threads<2)return json({},409);assets++;}}const response=json({...progress(),state:'verified',replayed});if(mode==='lost'){mode='success';throw new TypeError('Fictional acknowledgement lost');}if(mode==='hold'){mode='success';return new Promise(resolve=>{held=()=>resolve(response);notice.value='Acknowledgement held; commit already recorded';});}return response;}
  const match=url.match(/^\\/vault\\/api\\/board-history\\/(42|43)\\/(entry|export|assets\\/[^/]+\\/download)$/);if(match){const data=entry(Number(match[1])-42);if(match[2]==='entry')return json(data);if(match[2]==='export')return new Response('Fictional protected board original\\n'+JSON.stringify(data),{headers:{'Content-Type':'text/plain; charset=UTF-8'}});return new Response(Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg=='),c=>c.charCodeAt(0)),{headers:{'Content-Type':'application/octet-stream'}});}return json({},404);};
 grant();
 createApp({components:{Import,History},setup(){return{history,calls,notice,choose(value){mode=value;notice.value='Next response: '+value;},grant,deliver(){held?.();held=null;notice.value='Delivered held acknowledgement';},lock(){security.clearSensitive(true);notice.value='Fictional Vault locked';}};},template:${JSON.stringify(fixtureTemplate)}}).mount('#app');
 `;
            },
            configureServer(vite) {
                vite.middlewares.use(async (req, res, next) => {
                    if (!req.url?.startsWith("/board-fixture")) return next();
                    const he = req.url.includes("he");
                    res.setHeader("Content-Type", "text/html");
                    res.end(
                        await vite.transformIndexHtml(
                            req.url,
                            '<!doctype html><html lang="' +
                                (he ? "he" : "en") +
                                '" dir="' +
                                (he ? "rtl" : "ltr") +
                                '" data-crm-theme="green"><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>main{padding:24px;max-width:1000px;margin:auto}pre{white-space:pre-wrap;overflow-wrap:anywhere}</style></head><body class="crm-auth"><main id="app"></main><script type="module" src="/@id/__x00__virtual:vault-board-ui"></script></body></html>',
                        ),
                    );
                });
            },
        },
    ],
    server: { host: "127.0.0.1", port: 0, hmr: false },
});
await server.listen();
console.log(
    JSON.stringify({
        fixture_only: true,
        url:
            "http://127.0.0.1:" +
            server.httpServer.address().port +
            "/board-fixture",
        he_url:
            "http://127.0.0.1:" +
            server.httpServer.address().port +
            "/board-fixture?he",
        Source_calls: 0,
        SQL: 0,
    }),
);
let closing = false;
async function close() {
    if (closing) return;
    closing = true;
    await server.close();
    rmSync(envDir, { recursive: true, force: true });
    process.exit(0);
}
process.on("SIGINT", close);
process.on("SIGTERM", close);
