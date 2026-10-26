// LF-1404 — o histórico das simulações internas (Simulations/History.jsx).
//
// O que se prova aqui, renderizando a página com props do servidor:
//   • sem equipa não há filtro de membro nem contagens por pessoa;
//   • com equipa aparecem os dois e cada linha diz quem simulou;
//   • só a linha com `can_open` (a simulação de seguros do próprio) liga ao
//     detalhe — o detalhe leva os dados do cliente;
//   • um perfil só de crédito não vê o filtro «Seguros» nem a coluna.
//
// Run: `node tests/js/simulacoesHistorico.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = bundleDir('simulacoes-historico-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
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
    external: ['react', 'react-dom', 'react/jsx-runtime', 'lucide-react'],
    alias: { '@/Layouts/AuthenticatedLayout': layout, '@': join(root, 'resources/js'), '@inertiajs/react': stub },
});
const Page = (await import(pathToFileURL(out).href)).default;

globalThis.route = (name, param) => {
    if (name === 'simulation.view' && (param === undefined || param === null)) {
        throw new Error(`Ziggy error: '${name}' missing required parameter`);
    }
    return `/__route__/${name}/${param ?? ''}`;
};

const mineIns = { key: 'insurance-1', id: 1, kind: 'insurance', type: 'health', created_at: '2026-10-10T10:00:00Z', user_id: 7, user_name: 'Eu Mesmo', amount: 12.5, capital: '50000', term_years: null, can_open: true };
const teamCredit = { key: 'credit-4', id: 4, kind: 'credit', type: 'Aquisição', created_at: '2026-10-11T10:00:00Z', user_id: 9, user_name: 'Carla Consultora', amount: 150000, capital: null, term_years: 30, can_open: false };
const teamIns = { key: 'insurance-2', id: 2, kind: 'insurance', type: 'vp', created_at: '2026-10-11T10:00:00Z', user_id: 9, user_name: 'Carla Consultora', amount: null, capital: null, term_years: null, can_open: false };

const base = {
    auth: { user: { id: 7, roles: [] } },
    filters: { membro: null, tipo: 'all', de: '2026-10-01', ate: '2026-10-20' },
    canSeeInsurance: true,
};
const props = (data, extra = {}) => ({ ...base, simulations: { data, total: data.length, current_page: 1, last_page: 1 }, ...extra });
const render = (p) => renderToStaticMarkup(React.createElement(Page, p));

let failures = 0;
const check = (label, fn) => {
    try { fn(); console.log(`  ok  ${label}`); }
    catch (e) { failures++; console.log(`  FAIL ${label}\n       ${e.message}`); }
};

check('sem equipa: nem filtro de membro nem contagens por pessoa', () => {
    const html = render(props([mineIns], { summary: [{ user_id: 7, name: 'Eu Mesmo', insurance: 1, credit: 0, total: 1 }], members: [] }));
    assert.ok(!html.includes('Toda a equipa'));
    assert.ok(!html.includes('Contagens por pessoa'));
    assert.ok(html.includes('Seguro · Saúde'));
});

check('só a simulação de seguros do próprio liga ao detalhe', () => {
    const html = render(props([mineIns, teamIns, teamCredit], { summary: [], members: [{ id: 7, name: 'Eu Mesmo' }, { id: 9, name: 'Carla Consultora' }] }));
    assert.ok(html.includes('/__route__/simulation.view/1'));
    assert.ok(!html.includes('/__route__/simulation.view/2'));
    assert.ok(!html.includes('/__route__/simulation.view/4'));
});

check('com equipa: filtro de membro, contagens e quem simulou', () => {
    const summary = [
        { user_id: 7, name: 'Eu Mesmo', insurance: 1, credit: 0, total: 1 },
        { user_id: 9, name: 'Carla Consultora', insurance: 1, credit: 1, total: 2 },
    ];
    const html = render(props([mineIns, teamIns, teamCredit], { summary, members: [{ id: 7, name: 'Eu Mesmo' }, { id: 9, name: 'Carla Consultora' }] }));
    assert.ok(html.includes('Toda a equipa'));
    assert.ok(html.includes('Eu Mesmo (eu)'));
    assert.ok(html.includes('Contagens por pessoa no período'));
    assert.ok(html.includes('· Carla Consultora'));
    assert.ok(html.includes('Crédito · Aquisição'));
    assert.ok(html.includes('30 anos'));
});

check('campos nulos não rebentam e a lista vazia explica-se', () => {
    assert.doesNotThrow(() => render(props([teamIns], { summary: [], members: [] })));
    assert.ok(render(props([], { summary: [], members: [] })).includes('Não existem simulações no período escolhido.'));
});

check('perfil só de crédito: sem filtro «Seguros» nem coluna', () => {
    const html = render(props([teamCredit], {
        canSeeInsurance: false,
        filters: { ...base.filters, tipo: 'credit' },
        summary: [{ user_id: 7, name: 'Eu Mesmo', insurance: 0, credit: 1, total: 1 }, { user_id: 9, name: 'Carla Consultora', insurance: 0, credit: 0, total: 0 }],
        members: [{ id: 7, name: 'Eu Mesmo' }, { id: 9, name: 'Carla Consultora' }],
    }));
    assert.ok(!html.includes('Seguros e crédito'));
    assert.ok(!html.includes('>Seguros<'));
});

if (failures) {
    console.log(`\n${failures} falha(s)`);
    process.exit(1);
}
