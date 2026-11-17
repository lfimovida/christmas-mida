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
import Reconciler from 'react-reconciler';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const dir = bundleDir('simulacoes-tab-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, `
import React from 'react';
export const router = { post() {}, get(...a) { (globalThis.__gets ??= []).push(a); }, visit() {}, reload() {} };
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

// LF-100829: desde LF-100637 (5b67c7295, auditoria de segurança) «VER DETALHES»
// abre SEMPRE a página interna por id: a página pública por token deixou de
// mostrar os dados do formulário. Estas duas verificações ainda pediam a
// ligação ao token e estavam vermelhas em main desde então.
check('separador público: «VER DETALHES» abre a página interna por id, nunca a do token', () => {
    const html = render(page([pub], 'public'));
    assert.ok(html.includes('/__route__/simulation.view/1'));
    assert.ok(!html.includes('simulation.view.public'));
});
check('campos nulos (email, telefone, prémio) não rebentam', () => {
    assert.doesNotThrow(() => render(page([pub], 'public')));
});
check('simulação pública sem token não rebenta a página e liga pela página interna', () => {
    const html = render(page([{ ...pub, public_token: null }], 'public'));
    assert.ok(html.includes('Simulações Públicas'));
    assert.ok(html.includes('VER DETALHES'));
    assert.ok(html.includes('/__route__/simulation.view/1'));
});
check('«As minhas» continua a ligar por id', () => {
    assert.ok(render(page([mine], 'my')).includes('/__route__/simulation.view/2'));
});
check('separador público com dados do separador anterior (transição) não rebenta', () => {
    assert.doesNotThrow(() => render(page([mine], 'public')));
});

// ---- Transição real: MESMA instância do componente, props que mudam depois do clique ----
// (como o Inertia com preserveState). renderToStaticMarkup não tem estado nem
// re-render, por isso usa-se um renderer mínimo sobre o react-reconciler (já no
// lockfile, dependência transitiva): modo legacy = atualizações síncronas.
const host = {
    now: Date.now, supportsMutation: true, isPrimaryRenderer: true,
    supportsPersistence: false, supportsHydration: false,
    scheduleTimeout: setTimeout, cancelTimeout: clearTimeout, noTimeout: -1,
    getRootHostContext: () => ({}), getChildHostContext: (c) => c,
    prepareForCommit: () => null, resetAfterCommit() {}, getPublicInstance: (i) => i,
    createInstance: (type, props) => ({ type, props, children: [] }),
    createTextInstance: (text) => ({ text }),
    appendInitialChild: (p, c) => p.children.push(c),
    finalizeInitialChildren: () => false, prepareUpdate: () => true,
    shouldSetTextContent: () => false, clearContainer: (c) => { c.children = []; },
    appendChild: (p, c) => p.children.push(c), appendChildToContainer: (p, c) => p.children.push(c),
    insertBefore: (p, c, b) => p.children.splice(p.children.indexOf(b), 0, c),
    insertInContainerBefore: (p, c, b) => p.children.splice(p.children.indexOf(b), 0, c),
    removeChild: (p, c) => p.children.splice(p.children.indexOf(c), 1),
    removeChildFromContainer: (p, c) => p.children.splice(p.children.indexOf(c), 1),
    commitUpdate: (i, _u, _t, _o, np) => { i.props = np; }, commitTextUpdate: (i, _o, t) => { i.text = t; },
    preparePortalMount() {}, detachDeletedInstance() {}, getCurrentEventPriority: () => 16,
    getInstanceFromNode: () => null, beforeActiveInstanceBlur() {}, afterActiveInstanceBlur() {},
    prepareScopeUpdate() {}, getInstanceFromScope: () => null,
};
const rec = Reconciler(host);
const mount = () => {
    const container = { children: [] };
    const root = rec.createContainer(container, 0, null, false, null, '', () => {}, null);
    return { container, set: (el) => rec.updateContainer(el, root, null, () => {}) };
};
const flat = (n, out = []) => { if (n.text !== undefined) out.push(n.text); else n.children.forEach((c) => flat(c, out)); return out; };
const text = (c) => flat(c).join('|');
const buttons = (n, out = []) => { if (n.type === 'button') out.push(n); (n.children ?? []).forEach((c) => buttons(c, out)); return out; };
const tabBtn = (c, label) => buttons(c).find((b) => flat(b).join('') === label);
// LF-100369 (merge 19/10): o separador ativo passou do token lf-blue para primary (a mesma cor da marca).
const active = (c, label) => /(?:^|\s)border-(?:lf-blue|primary)(?:\s|$)/.test(tabBtn(c, label).props.className);
const el = (props) => React.createElement(Page, props);

check('transição: «As minhas» -> props públicas na mesma instância: sem excepção, destaque e campos públicos só depois', () => {
    const m = mount();
    const wantsOwn = { ...mine, premium_fractioned: 10 };
    m.set(el(page([wantsOwn], 'my')));
    assert.ok(active(m.container, 'As Minhas Simulações') && !active(m.container, 'Simulações Públicas'));
    assert.ok(!text(m.container).includes('Deseja ser contactado') && !text(m.container).includes('Atribuir'));
    assert.doesNotThrow(() => m.set(el(page([{ ...pub, email: 'a@b.pt' }], 'public'))));
    assert.ok(active(m.container, 'Simulações Públicas') && !active(m.container, 'As Minhas Simulações'));
    const t = text(m.container);
    assert.ok(t.includes('Deseja ser contactado') && t.includes('Atribuir') && t.includes('a@b.pt'));
});
check('clique em «Simulações Públicas» não destaca o separador nem lança até as props mudarem', () => {
    globalThis.__gets = [];
    const m = mount();
    m.set(el(page([mine], 'my')));
    assert.doesNotThrow(() => tabBtn(m.container, 'Simulações Públicas').props.onClick());
    assert.deepEqual(globalThis.__gets[0]?.[1], { tab: 'public' }, 'pede o separador ao servidor');
    assert.ok(!active(m.container, 'Simulações Públicas'), 'destacou antes de as props chegarem');
    assert.ok(active(m.container, 'As Minhas Simulações'));
    const t = text(m.container);
    assert.ok(!t.includes('Deseja ser contactado') && !t.includes('Atribuir'), 'campos públicos nas linhas próprias');
});

if (failures) { console.log(`${failures} falha(s)`); process.exit(1); }
