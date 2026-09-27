// LF-100369 — a lógica por trás de três correcções de interacção da auditoria
// de UI:
//   • D6  — um clique em «Entrar» = um POST (guarda síncrona) e a mensagem de
//           «palavra-passe redefinida» desenhada no login;
//   • B3  — `pressable`: um contentor clicável responde a Enter/Espaço, mas só
//           quando o foco é dele (não quando é de um botão lá dentro);
//   • U12 — `trapTab`: o Tab não sai de um diálogo feito à mão.
//
// O Login corre no reactHarness (render real com estado): o `useForm` é um stub
// que grava cada `post` sem chamar o `onFinish` — é assim que um pedido «em
// curso» se vê, e é nessa janela que os cliques repetidos entravam.
//
// Correr: `node tests/js/uiFixesInteraction.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';
import { createSubmitGuard } from '../../resources/js/lib/submitGuard.js';
import { pressable } from '../../resources/js/lib/pressable.js';
import { trapTab } from '../../resources/js/lib/focusTrap.js';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// ── submitGuard ─────────────────────────────────────────────────────────────

test('submitGuard: três envios seguidos antes de o pedido acabar = um envio', () => {
    const guard = createSubmitGuard();
    const sent = [];
    const send = (release) => sent.push(release);

    assert.equal(guard.run(send), true, 'âncora: o primeiro clique envia');
    assert.equal(sent.length, 1);
    assert.equal(guard.run(send), false);
    assert.equal(guard.run(send), false);
    assert.equal(sent.length, 1, 'os cliques 2 e 3 são ignorados enquanto o pedido corre');

    sent[0](); // o pedido acabou (onFinish)
    assert.equal(guard.busy, false);
    assert.equal(guard.run(send), true, 'depois do fim, um novo envio passa');
    assert.equal(sent.length, 2);
});

// ── Login (render real) ─────────────────────────────────────────────────────

const INERTIA_STUB = `
import React from 'react';
export const Head = () => null;
export const Link = ({ children, href }) => React.createElement('a', { href }, children);
export function useForm(initial) {
    const [data, setDataState] = React.useState(initial);
    return {
        data,
        setData: (k, v) => setDataState((d) => ({ ...d, [k]: v })),
        post: (url, opts) => globalThis.__posts.push({ url, opts }),
        processing: false,
        errors: {},
        reset: () => {},
    };
}
`;
globalThis.route = (name) => '/__route__/' + name;

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'uifix-login-'));
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const out = join(dir, 'login.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Auth/Login.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': stub },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
});
const Login = (await import(pathToFileURL(out).href)).default;

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const all = (tree, pred) => { const o = []; walk(tree, (n) => { if (pred(n)) o.push(n); }); return o; };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));

test('Login: três submissões com o pedido em curso mandam UM post; depois do fim, volta a mandar', () => {
    globalThis.__posts = [];
    const tree = render(React.createElement(Login, { status: null, canResetPassword: true }));
    const [form] = all(tree, (n) => n.type === 'form');
    assert.ok(form, 'âncora: o formulário existe');

    const submit = () => act(() => form.props.onSubmit({ preventDefault() {} }));
    submit();
    assert.equal(globalThis.__posts.length, 1, 'âncora: o primeiro envio chega ao post');
    assert.equal(globalThis.__posts[0].url, '/__route__/login');
    submit();
    submit();
    assert.equal(globalThis.__posts.length, 1, 'os cliques 2 e 3 não geram POST');

    act(() => globalThis.__posts[0].opts.onFinish());
    submit();
    assert.equal(globalThis.__posts.length, 2, 'acabado o pedido, o botão volta a funcionar');
});

test('Login: o `status` (palavra-passe redefinida) aparece no ecrã, e só quando existe', () => {
    const msg = 'A sua palavra-passe foi redefinida.';
    const withStatus = render(React.createElement(Login, { status: msg, canResetPassword: true }));
    const shown = all(withStatus, (n) => n.props?.role === 'status');
    assert.equal(shown.length, 1, 'âncora: há uma linha de estado');
    assert.equal(textOf(shown[0]).trim(), msg);

    const without = render(React.createElement(Login, { status: null, canResetPassword: true }));
    assert.equal(all(without, (n) => n.props?.role === 'status').length, 0);
});

test('Login: os dois campos têm nome (label) e o botão diz «Entrar»', () => {
    const tree = render(React.createElement(Login, { status: null, canResetPassword: true }));
    const labels = all(tree, (n) => n.type === 'label' && n.props.htmlFor);
    const byFor = Object.fromEntries(labels.map((l) => [l.props.htmlFor, textOf(l).trim()]));
    assert.equal(byFor.email, 'Email');
    assert.equal(byFor.password, 'Palavra-passe');
    const buttons = all(tree, (n) => n.type === 'button' && n.props.type === 'submit');
    assert.equal(buttons.length, 1);
    assert.equal(textOf(buttons[0]).trim(), 'Entrar');
});

// ── pressable ───────────────────────────────────────────────────────────────

test('pressable: Enter e Espaço no próprio contentor activam; num filho, não', () => {
    let calls = 0;
    const p = pressable(() => { calls++; }, 'Abrir');
    assert.equal(p.role, 'button');
    assert.equal(p.tabIndex, 0);
    assert.equal(p['aria-label'], 'Abrir');

    const self = {};
    const key = (k, target = self) => {
        let prevented = false;
        p.onKeyDown({ key: k, target, currentTarget: self, preventDefault() { prevented = true; } });
        return prevented;
    };
    assert.equal(key('Enter'), true, 'âncora: Enter no contentor é consumido');
    assert.equal(calls, 1);
    key(' ');
    assert.equal(calls, 2, 'Espaço também activa');
    key('Enter', { other: true });
    assert.equal(calls, 2, 'Enter num botão lá de dentro não é do cartão');
    key('a');
    assert.equal(calls, 2, 'outras teclas não fazem nada');
});

// ── trapTab ─────────────────────────────────────────────────────────────────

function fakeDialog(n) {
    let focused = null;
    const items = Array.from({ length: n }, (_, i) => ({ id: i, focus() { focused = this; } }));
    const container = {
        querySelectorAll: () => items,
        contains: (el) => items.includes(el),
    };
    return { items, container, focused: () => focused };
}
const tab = (shiftKey = false) => {
    const e = { key: 'Tab', shiftKey, prevented: false, preventDefault() { this.prevented = true; } };
    return e;
};

test('trapTab: Tab no último volta ao primeiro; Shift+Tab no primeiro vai ao último', () => {
    const d = fakeDialog(3);
    const e1 = tab();
    assert.equal(trapTab(e1, d.container, d.items[2]), true, 'âncora: no último, intervém');
    assert.equal(e1.prevented, true);
    assert.equal(d.focused(), d.items[0]);

    const e2 = tab(true);
    assert.equal(trapTab(e2, d.container, d.items[0]), true);
    assert.equal(d.focused(), d.items[2]);
});

test('trapTab: a meio deixa o browser andar; com o foco fora, puxa-o para dentro', () => {
    const d = fakeDialog(3);
    const mid = tab();
    assert.equal(trapTab(mid, d.container, d.items[1]), false);
    assert.equal(mid.prevented, false, 'Tab normal entre elementos do diálogo');

    const outside = tab();
    assert.equal(trapTab(outside, d.container, { elsewhere: true }), true, 'foco atrás do fundo escuro');
    assert.equal(d.focused(), d.items[0]);
    assert.equal(trapTab({ key: 'Enter', preventDefault() {} }, d.container, d.items[2]), false, 'só o Tab conta');
});
