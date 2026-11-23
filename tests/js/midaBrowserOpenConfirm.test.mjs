// LF-100716 (t42 UI MED) — o aviso «A Mida quer abrir: <URL>» leva o foco para
// «Cancelar» ao aparecer (um segundo Enter não abre o site), é um alertdialog e
// Esc dentro do aviso = «Cancelar» (sem listener no document: não fecha a Mida).
// Render real com o reactHarness; `document` é um stub com listeners de teclado
// e o foco é observado com um `focus()` espião (como atRiskPopupA11y).
//
// Correr: `node tests/js/midaBrowserOpenConfirm.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import React from 'react';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const out = join(bundleDir('mida-open-confirm-'), 'confirm.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Components/Mida/BrowserOpenConfirm.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'], loader: { '.jsx': 'jsx' },
});
const BrowserOpenConfirm = (await import(pathToFileURL(out).href)).default;

const listeners = new Map();
globalThis.document = {
    addEventListener: (t, fn) => { if (!listeners.has(t)) listeners.set(t, new Set()); listeners.get(t).add(fn); },
    removeEventListener: (t, fn) => listeners.get(t)?.delete(fn),
};
const press = (key) => act(() => { for (const fn of [...(listeners.get('keydown') ?? [])]) fn({ key, preventDefault() {} }); });
let focused = null;
Object.defineProperty(Object.prototype, 'focus', { configurable: true, enumerable: false, writable: true, value: function focus() { focused = this; } });

const walk = (n, fn) => { for (const c of n.children ?? []) { fn(c); walk(c, fn); } };
const all = (tree, pred) => { const o = []; walk(tree, (n) => { if (pred(n)) o.push(n); }); return o; };
const textOf = (n) => (n.text !== undefined ? n.text : (n.children ?? []).map(textOf).join(''));
const URL_ = 'https://www.exemplo.pt/pesquisa?q=seguro';

let passed = 0;
function test(name, fn) { focused = null; listeners.clear(); fn(); passed++; console.log('  ok -', name); }

test('ao aparecer, o foco vai para «Cancelar» (nunca «Abrir») e o aviso é um alertdialog', () => {
    const answers = [];
    const tree = render(React.createElement(BrowserOpenConfirm, { url: URL_, onAnswer: (a) => answers.push(a) }));
    const dialog = all(tree, (n) => n.props?.role === 'alertdialog')[0];
    assert.ok(dialog, 'alertdialog');
    assert.strictEqual(dialog.props['aria-live'], undefined);
    const described = all(tree, (n) => n.props?.id === dialog.props['aria-describedby'])[0];
    assert.strictEqual(textOf(described), `A Mida quer abrir: ${URL_}`);
    assert.ok(focused, 'alguém recebeu o foco');
    assert.strictEqual(focused.type, 'button');
    assert.strictEqual(textOf(focused), 'Cancelar');
    assert.deepStrictEqual(answers, []);
    tree.unmount();
});

test('Esc dentro do aviso = «Cancelar» e não sobe; outra tecla não responde; nenhum listener no document', () => {
    const answers = [];
    const tree = render(React.createElement(BrowserOpenConfirm, { url: URL_, onAnswer: (a) => answers.push(a) }));
    const dialog = all(tree, (n) => n.props?.role === 'alertdialog')[0];
    let stopped = 0;
    const key = (k) => act(() => dialog.props.onKeyDown({ key: k, preventDefault() {}, stopPropagation() { stopped++; } }));
    key('Enter');
    assert.deepStrictEqual(answers, []);
    key('Escape');
    assert.deepStrictEqual(answers, [false]);
    assert.strictEqual(stopped, 1);
    assert.strictEqual((listeners.get('keydown') ?? new Set()).size, 0);
    tree.unmount();
});

test('os botões respondem true / false', () => {
    const answers = [];
    const tree = render(React.createElement(BrowserOpenConfirm, { url: URL_, onAnswer: (a) => answers.push(a) }));
    const buttons = all(tree, (n) => n.type === 'button');
    assert.deepStrictEqual(buttons.map(textOf), ['Abrir', 'Cancelar']);
    act(() => buttons[0].props.onClick());
    act(() => buttons[1].props.onClick());
    assert.deepStrictEqual(answers, [true, false]);
    tree.unmount();
});

delete Object.prototype.focus;
console.log(`\n${passed} passed`);
