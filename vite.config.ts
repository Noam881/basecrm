import {defineConfig} from 'vite';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import {wayfinder} from '@laravel/vite-plugin-wayfinder';
import {fileURLToPath,URL} from 'node:url';
import {readdirSync,existsSync} from 'node:fs';
// Optional installed packages may supply a standalone portal without booting the CRM app.
const portals=readdirSync('vendor/awove').map(name=>`vendor/awove/${name}/resources/js/portal.ts`).filter(path=>existsSync(path)).sort();
export default defineConfig({plugins:[laravel({input:['resources/css/app.css','resources/js/app.ts',...portals],refresh:true}),tailwindcss(),vue(),wayfinder({formVariants:true})],resolve:{alias:{'@':fileURLToPath(new URL('./resources/js',import.meta.url))}}});
