// LF-1156 — «Simulações Públicas» abria uma página em branco ao clicar no separador.
//
// Causa: o separador era estado local e mudava no clique, enquanto as props
// `simulations` ainda eram as de «As minhas» (sem public_token). O cartão público
// chamava route('simulation.view.public', undefined); o Ziggy lança com
// parâmetro em falta e a árvore React desmontava (sem erro visível).
// Agora o separador vem de `activeTab` (servidor).
//
// Run: `node tests/js/simulacoesSeparadorPublico.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = bundleDir('simulacoes-tab-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const useForm = () => ({});
export const Link = ({ href, children, className }) => React.createElement('a', { href, className }, children);
export const Head = () => null;
`);
const layout = join(dir, 'layout-stub.jsx');
writeFileSync(layout, `import React from 'react';
export default function L({ children }) { return React.createElement('main', null, children); }`);
const out = join(dir, 'bundle.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Simulations/Index.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@/Layouts/AuthenticatedLayout': layout, '@': join(root, 'resources/js'), '@inertiajs/react': stub },
});
const Page = (await import(pathToFileURL(out).href)).default;

// Como o Ziggy: lança se faltar o parâmetro obrigatório.
globalThis.route = (name, param) => {
    if (name.startsWith('simulation.view') && (param === undefined || param === null)) {
        throw new Error(`Ziggy error: '${name}' missing required parameter`);
    }
    return `/__route__/${name}/${param ?? ''}`;
};

const base = { auth: { user: { roles: [] } }, canAssign: true, users: [] };
const page = (data, activeTab) => ({ ...base, activeTab, simulations: { data, links: [] } });
const render = (props) => renderToStaticMarkup(React.createElement(Page, props));

let failures = 0;
const check = (label, fn) => {
    try { fn(); console.log(`  ok  ${label}`); }
    catch (e) { failures++; console.log(`  FAIL ${label}\n       ${e.message}`); }
};

const pub = { id: 1, simulation_type: 'health', created_at: '2026-09-01T10:00:00Z', public_token: 'tok123', email: null, phone: null, premium_fractioned: null, assigned_to: null, assigned_id: null, wants_contact: false };
const mine = { id: 2, simulation_type: 'vp', created_at: '2026-09-01T10:00:00Z', premium_fractioned: 10 };

check('separador público com token: lista com ligação ao token', () => {
    assert.ok(render(page([pub], 'public')).includes('/__route__/simulation.view.public/tok123'));
});
check('campos nulos (email, telefone, prémio) não rebentam', () => {
    assert.doesNotThrow(() => render(page([pub], 'public')));
});
check('simulação pública sem token não rebenta a página e esconde «VER DETALHES»', () => {
    const html = render(page([{ ...pub, public_token: null }], 'public'));
    assert.ok(!html.includes('VER DETALHES'));
    assert.ok(html.includes('Simulações Públicas'));
});
check('«As minhas» continua a ligar por id', () => {
    assert.ok(render(page([mine], 'my')).includes('/__route__/simulation.view/2'));
});
check('separador público com dados do separador anterior (transição) não rebenta', () => {
    assert.doesNotThrow(() => render(page([mine], 'public')));
});

if (failures) { console.log(`${failures} falha(s)`); process.exit(1); }
