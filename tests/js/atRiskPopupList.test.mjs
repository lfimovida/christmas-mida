// LF-100311 — o pop-up «Cliente Cancelado» / «Atraso de Pagamento» passa a ser
// UM modal com a lista de todas as apólices pendentes, em vez de um modal por
// apólice que só mostrava a seguinte depois de fechada a anterior.
//
// Usa o reactHarness (render real com estado), porque o que se testa é o que
// acontece DEPOIS de um clique: «Fechar tudo» limpa, «Fechar» numa linha tira
// só essa, e o que se fechou fica guardado para o dia.
//
// Correr: `node tests/js/atRiskPopupList.test.mjs`.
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

const dir = bundleDir('atrisk-list-');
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

// localStorage em memória: o «fechado hoje» tem de ser observável.
let store;
globalThis.localStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
    removeItem: (k) => store.delete(k),
};

// ---- utilitários sobre a árvore do harness ----
const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => {
    if (node.text !== undefined) return node.text;
    return (node.children ?? []).map(textOf).join('');
};
const all = (tree, pred) => { const out = []; walk(tree, (n) => { if (pred(n)) out.push(n); }); return out; };
const rows = (tree) => all(tree, (n) => n.props?.['data-testid'] === 'at-risk-row');
const buttons = (node, label) => all(node, (n) => n.type === 'button' && textOf(n).trim() === label);
const click = (el) => act(() => { el.props.onClick({ preventDefault() {}, button: 0 }); });

const policy = (n, over = {}) => ({
    number: `7/10000${n}`, name: `Cliente Número ${n}`, phone: null, days: 30, amount: 50, level: 5,
    process_url: `/revisao/apolice/${n}`, ...over,
});

const mount = (policies) => {
    globalThis.__LF_TEST_PROPS__ = { atRiskPolicies: policies };
    return render(React.createElement(AtRiskPopup));
};

let passed = 0;
function test(name, fn) { store = new Map(); fn(); passed++; console.log('  ok -', name); }

test('N apólices → UM pop-up com N linhas, cada uma com a sua apólice e o seu destino', () => {
    const tree = mount([policy(1), policy(2, { level: 4 }), policy(3, { level: 1 })]);
    const list = rows(tree);
    assert.strictEqual(list.length, 3, 'uma linha por apólice');
    assert.ok(textOf(tree).includes('3 apólices'));
    [1, 2, 3].forEach((n, i) => {
        assert.ok(textOf(list[i]).includes(`7/10000${n}`), `a linha ${i} é a da apólice ${n}`);
        assert.ok(all(list[i], (e) => e.type === 'a' && e.props.href === `/revisao/apolice/${n}`).length === 1,
            `«Acede ao processo» da linha ${i} abre a apólice ${n}`);
    });
    assert.strictEqual(buttons(tree, 'Fechar tudo').length, 1);
    assert.strictEqual(all(tree, (n) => n.type === 'h2').length, 1, 'um só modal, não três empilhados');
});

test('«Fechar tudo» limpa a lista e guarda as N apólices como fechadas hoje', () => {
    const tree = mount([policy(1), policy(2), policy(3)]);
    assert.strictEqual(rows(tree).length, 3, 'âncora: a lista estava lá');

    click(buttons(tree, 'Fechar tudo')[0]);

    assert.strictEqual(tree.children.length, 0, 'nada fica no ecrã');
    const saved = JSON.parse([...store.values()][0]);
    assert.deepStrictEqual(saved.sort(), ['7/100001', '7/100002', '7/100003']);
});

test('«Fechar» numa linha tira só essa; com uma só volta ao pop-up em destaque', () => {
    const tree = mount([policy(1), policy(2), policy(3)]);

    click(buttons(rows(tree)[1], 'Fechar')[0]);
    const left = rows(tree);
    assert.strictEqual(left.length, 2);
    assert.ok(!textOf(tree).includes('7/100002'), 'a fechada desaparece');
    assert.ok(textOf(tree).includes('7/100001') && textOf(tree).includes('7/100003'));
    const d = new Date();
    const todayKey = `atrisk-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`;
    assert.deepStrictEqual(JSON.parse(store.get(todayKey) ?? '[]'), ['7/100002'], 'só a da linha fica fechada hoje');

    click(buttons(left[0], 'Fechar')[0]);
    assert.strictEqual(rows(tree).length, 0, 'já não é lista');
    assert.ok(textOf(tree).includes('7/100003'), 'mas a última continua');
    assert.strictEqual(buttons(tree, 'Fechar tudo').length, 0);
    assert.strictEqual(buttons(tree, 'Fechar').length, 1);
});

test('cada linha tem a cor do seu nível; a caixa não herda o vermelho do cancelado', () => {
    const RED = '#E5382F';
    const tree = mount([policy(1, { level: 5 }), policy(2, { level: 3 }), policy(3, { level: 1 })]);
    const [cancelled, late21, late] = rows(tree);

    assert.ok(cancelled.props.style.background.includes(RED), 'o cancelado é vermelho');
    assert.ok(!late21.props.style.background.includes(RED), 'o atraso ≥21 dias não é vermelho');
    assert.ok(!late.props.style.background.includes(RED), 'o atraso inicial não é vermelho');
    assert.notStrictEqual(late21.props.style.background, late.props.style.background, 'níveis diferentes, cores diferentes');

    // A caixa é o elemento com fundo próprio que contém o título (as linhas
    // também têm fundo, mas não contêm o título) — dentro do diálogo, seja ele
    // o próprio painel ou um invólucro lá dentro.
    const dialog = all(tree, (n) => n.props?.role === 'dialog')[0];
    const boxes = [dialog, ...all(dialog, () => true)]
        .filter((n) => n.props?.style?.background && all(n, (c) => c.type === 'h2').length > 0);
    assert.strictEqual(boxes.length, 1, 'âncora: uma caixa com fundo à volta do título');
    assert.ok(!boxes[0].props.style.background.includes(RED), 'a caixa da lista é neutra');
});

test('as fechadas hoje não voltam', () => {
    const d = new Date();
    store.set(`atrisk-popup-dismissed-${d.getFullYear()}-${d.getMonth() + 1}-${d.getDate()}`, JSON.stringify(['7/100001']));
    const tree = mount([policy(1), policy(2), policy(3)]);
    assert.strictEqual(rows(tree).length, 2);
    assert.ok(!textOf(tree).includes('7/100001'));
});

console.log(`\n${passed} passed`);
