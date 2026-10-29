// LF-100572 — clicking a name in «Contagens por pessoa» filters the list by
// that person; the «Membro» select must say so too. Before the fix the list
// showed one person while the select still read «Toda a equipa», and the next
// «Filtrar» silently went back to everyone.
//
// Run: `node tests/js/simulacoesHistoricoMembro.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = bundleDir('simulacoes-historico-membro-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, `
import React from 'react';
export const router = { get(url, params) { globalThis.__visits.push(params); }, post() {}, visit() {}, reload() {} };
export const Link = ({ href, children, className }) => React.createElement('a', { href, className }, children);
export const Head = () => null;
`);
const layout = join(dir, 'layout-stub.jsx');
writeFileSync(layout, `import React from 'react';
export default function L({ children }) { return React.createElement('main', null, children); }`);
const out = join(dir, 'bundle.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Simulations/History.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime', 'react-reconciler', 'lucide-react'],
    alias: { '@/Layouts/AuthenticatedLayout': layout, '@': join(root, 'resources/js'), '@inertiajs/react': stub },
});
const Page = (await import(pathToFileURL(out).href)).default;
globalThis.route = (name) => `/__route__/${name}`;

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const all = (tree, pred) => { const found = []; walk(tree, (n) => { if (pred(n)) found.push(n); }); return found; };

const props = {
    auth: { user: { id: 7, roles: [] } },
    filters: { membro: null, tipo: 'all', de: '2026-10-01', ate: '2026-10-20' },
    canSeeInsurance: true,
    simulations: { data: [], total: 0, current_page: 1, last_page: 1 },
    summary: [
        { user_id: 7, name: 'Eu Mesmo', insurance: 0, credit: 0, total: 0 },
        { user_id: 9, name: 'Carla Consultora', insurance: 1, credit: 1, total: 2 },
    ],
    members: [{ id: 7, name: 'Eu Mesmo' }, { id: 9, name: 'Carla Consultora' }],
};

globalThis.__visits = [];
const tree = render(React.createElement(Page, props));
const memberSelect = () => all(tree, (n) => n.type === 'select')[0];
const nameButton = all(tree, (n) => n.type === 'button' && textOf(n).trim() === 'Carla Consultora')[0];
assert.ok(nameButton, 'the counts table has a button per person');

act(() => { nameButton.props.onClick({ preventDefault() {} }); });

assert.strictEqual(String(globalThis.__visits.at(-1).membro), '9', 'the click filters by that person');
assert.strictEqual(String(memberSelect().props.value), '9', 'the «Membro» select shows the person the list is filtered by');
console.log('  ok - a name in «Contagens por pessoa» sets the «Membro» select');

const form = all(tree, (n) => n.type === 'form')[0];
act(() => { form.props.onSubmit({ preventDefault() {} }); });
assert.strictEqual(String(globalThis.__visits.at(-1).membro), '9', '«Filtrar» right after keeps that person');
console.log('  ok - «Filtrar» right after keeps the person');
