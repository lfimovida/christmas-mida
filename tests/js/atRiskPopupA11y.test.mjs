// LF-100330 — os dois modais do pop-up de apólices em risco são diálogos
// acessíveis: role="dialog" + aria-modal com o título como nome, foco no título
// ao abrir e Esc a fechar SÓ nesta visita (não grava «fechado hoje»: um Esc por
// engano não esconde avisos de risco até amanhã; os botões é que gravam).
//
// Usa o reactHarness (render real com estado e efeitos). O `document` é um
// stub que guarda os listeners de teclado, para a tecla ser despachada como o
// browser a despacharia; o foco é observado com um `focus()` espião nos nós do
// harness (objetos simples, sem métodos de DOM).
//
// Correr: `node tests/js/atRiskPopupA11y.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const INERTIA_STUB = `
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__LF_TEST_PROPS__ || {} });
export const Link = () => null;
export const Head = () => null;
`;

// LF-100369 B4: o pop-up é o `@/Components/Modal` (Headless UI), que monta num
// portal e sem DOM não desenha nada. Aqui entra um duplo que cumpre o CONTRATO
// do Modal — `show` falso = nada; role="dialog" + aria-modal com o nome do
// `labelledBy`; Esc → `onClose` (ou `onEscape` se não for `closeable`);
// `initialFocus` recebe o foco ao abrir. O que se testa é o pop-up.
const MODAL_STUB = `
import React, { useEffect } from 'react';
export default function Modal({ show = false, children, closeable = true, onClose = () => {}, onEscape, labelledBy, initialFocus }) {
    useEffect(() => {
        if (!show || typeof document === 'undefined' || typeof document.addEventListener !== 'function') return undefined;
        const onKey = (e) => { if (e.key === 'Escape') { if (closeable) onClose(); else if (onEscape) onEscape(); } };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [show, closeable, onClose, onEscape]);
    useEffect(() => { if (show) initialFocus?.current?.focus?.(); }, [show]);
    return show ? React.createElement('div', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': labelledBy }, children) : null;
}
`;

globalThis.route = (name) => '/__route__/' + name;

const dir = bundleDir('atrisk-a11y-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const modalStub = join(dir, 'modal-stub.jsx');
writeFileSync(modalStub, MODAL_STUB);
const out = join(dir, 'popup.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Homepage/AtRiskPopup.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': stub, '@/Components/Modal': modalStub },
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});

const AtRiskPopup = (await import(pathToFileURL(out).href)).default;

let store;
globalThis.localStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
    removeItem: (k) => store.delete(k),
};

// document com listeners reais (add/remove), para o Esc passar pela mesma porta.
// Limpo a cada teste: o harness não desmonta as árvores dos testes anteriores,
// e os listeners delas não podem receber o Esc do teste seguinte.
const listeners = new Map();
globalThis.document = {
    addEventListener: (type, fn) => { if (!listeners.has(type)) listeners.set(type, new Set()); listeners.get(type).add(fn); },
    removeEventListener: (type, fn) => listeners.get(type)?.delete(fn),
};
const press = (key) => act(() => { for (const fn of [...(listeners.get('keydown') ?? [])]) fn({ key, preventDefault() {} }); });

// Espião de foco: os nós do harness são objetos simples e herdam isto.
let focused = null;
Object.defineProperty(Object.prototype, 'focus', {
    configurable: true, enumerable: false, writable: true,
    value: function focus() { focused = this; },
});

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const all = (tree, pred) => { const o = []; walk(tree, (n) => { if (pred(n)) o.push(n); }); return o; };
const rows = (tree) => all(tree, (n) => n.props?.['data-testid'] === 'at-risk-row');
const dialogs = (tree) => all(tree, (n) => n.props?.role === 'dialog');

const policy = (n, over = {}) => ({
    number: `7/10000${n}`, name: `Cliente Número ${n}`, phone: null, days: 30, amount: 50, level: 5,
    process_url: `/revisao/apolice/${n}`, ...over,
});
const mount = (policies) => {
    globalThis.__LF_TEST_PROPS__ = { atRiskPolicies: policies };
    return render(React.createElement(AtRiskPopup));
};
const todayKey = () => { const d = new Date(); return `atrisk-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`; };

let passed = 0;
function test(name, fn) { store = new Map(); focused = null; listeners.clear(); fn(); passed++; console.log('  ok -', name); }

for (const [label, list] of [['uma apólice', [policy(1)]], ['lista', [policy(1), policy(2), policy(3)]]]) {
    test(`${label}: role="dialog" + aria-modal, com o título como nome acessível`, () => {
        const tree = mount(list);
        const d = dialogs(tree);
        assert.strictEqual(d.length, 1, 'âncora: um diálogo no ecrã');
        assert.strictEqual(String(d[0].props['aria-modal']), 'true');
        const titleId = d[0].props['aria-labelledby'];
        const titles = all(d[0], (n) => n.type === 'h2' && n.props.id === titleId);
        assert.strictEqual(titles.length, 1, 'aria-labelledby aponta para o h2 dentro do diálogo');
        assert.ok(textOf(titles[0]).trim().length > 0);
    });

    test(`${label}: o foco vai para o título ao abrir`, () => {
        const tree = mount(list);
        assert.ok(focused, 'alguém recebeu o foco');
        assert.strictEqual(focused.type, 'h2');
        assert.strictEqual(focused, all(tree, (n) => n.type === 'h2')[0]);
        assert.strictEqual(focused.props.tabIndex, -1, 'um h2 só recebe foco com tabIndex=-1');
    });
}

test('uma apólice: Esc fecha-a nesta visita sem a guardar; volta na próxima', () => {
    const tree = mount([policy(7)]);
    assert.strictEqual(dialogs(tree).length, 1, 'âncora: aberto');
    press('Escape');
    assert.strictEqual(tree.children.length, 0, 'o modal saiu');
    assert.strictEqual(store.get(todayKey()), undefined, 'Esc não grava «fechado hoje»');
    listeners.clear();
    assert.strictEqual(dialogs(mount([policy(7)])).length, 1, 'na próxima visita à página inicial, volta');
});

test('lista: Esc fecha-a nesta visita sem gravar; outra tecla não fecha nada', () => {
    const tree = mount([policy(1), policy(2), policy(3)]);
    press('Enter');
    assert.strictEqual(rows(tree).length, 3, 'Enter não é Esc');
    press('Escape');
    assert.strictEqual(tree.children.length, 0, 'o modal saiu');
    assert.strictEqual(store.get(todayKey()), undefined, 'Esc não grava as três como vistas');
    listeners.clear();
    assert.strictEqual(rows(mount([policy(1), policy(2), policy(3)])).length, 3, 'as três voltam na próxima visita');
});

test('fechado, o listener sai: um Esc depois não mexe no que se guardou', () => {
    const tree = mount([policy(1)]);
    press('Escape');
    assert.strictEqual(tree.children.length, 0);
    assert.strictEqual((listeners.get('keydown') ?? new Set()).size, 0, 'nenhum listener de teclado pendurado');
});

delete Object.prototype.focus;
console.log(`\n${passed} passed`);
