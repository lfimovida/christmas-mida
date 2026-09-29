// LF-100418 (MEDIUM-1 da revisão do #211, LF-299) — o aviso «Documentação
// submetida há mais de 3 meses» só sinalizava. Agora, a quem pode invalidar:
//   - diz o caminho (Invalidar cada documento desatualizado, que manda ao
//     cliente o email de devolução com o motivo) e dá um botão para a lista;
//   - o «Invalidar» abre com a justificação do prazo já escrita (editável).
// Sem o prazo vencido, a justificação abre vazia como antes.
//
// Usa o reactHarness (render real com estado e efeitos).
//
// Correr: `node tests/js/docsRefreshDueAction.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { render, act } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';

globalThis.window = globalThis.window ?? { localStorage: { getItem: () => null, setItem() {} } };

const mod = await loadModule('Components/ProcessManagement/ClientSubmittedDocsCard.jsx');
const Card = mod.default;
const NOTE = mod.REFRESH_INVALIDATE_NOTE;

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const button = (tree, label) => { let r = null; walk(tree, (n) => { if (!r && n.type === 'button' && textOf(n).trim() === label) r = n; }); return r; };
const textarea = (tree) => { let r = null; walk(tree, (n) => { if (!r && n.type === 'textarea') r = n; }); return r; };

const props = (extra) => ({
    proposalId: 186,
    canManage: false,
    docsApproved: true,
    canInvalidate: true,
    docsRefreshDueAt: '19-09-2026',
    groups: [{
        label: '1.º Titular — Ana Sousa',
        holderId: 1,
        categories: [{
            id: 23,
            title: 'Recibos de vencimento',
            category_status: 'aprovado',
            files: [{ id: 901, name: 'recibo-junho.pdf', review_status: 'approved' }],
        }],
    }],
    ...extra,
});

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  ok -', name); };

test('prazo vencido: o aviso dá o botão e o Invalidar vem com o motivo do prazo', () => {
    const tree = render(React.createElement(Card, props({ docsRefreshDue: true })));
    // Âncora: o aviso está lá.
    assert.ok(textOf(tree).includes('Documentação submetida há mais de 3 meses.'), 'o aviso LF-299 aparece');
    assert.ok(button(tree, 'Pedir documentos atualizados'), 'o aviso tem o botão de ação');

    const inv = button(tree, 'Invalidar');
    assert.ok(inv, 'âncora: o documento validado tem o Invalidar');
    act(() => inv.props.onClick());
    assert.ok(NOTE && NOTE.includes('3 meses'), 'âncora: a justificação exportada fala do prazo');
    assert.strictEqual(textarea(tree)?.props.value, NOTE, 'a justificação vem preenchida com o motivo do prazo');
});

test('sem prazo vencido: nem aviso nem justificação pré-escrita', () => {
    const tree = render(React.createElement(Card, props({ docsRefreshDue: false })));
    assert.ok(!textOf(tree).includes('Documentação submetida há mais de 3 meses.'));
    const inv = button(tree, 'Invalidar');
    assert.ok(inv, 'âncora: o Invalidar existe na mesma');
    act(() => inv.props.onClick());
    assert.ok(textarea(tree), 'âncora: o diálogo abriu');
    assert.strictEqual(textarea(tree).props.value, '', 'a justificação abre vazia');
});

test('quem não pode invalidar vê o aviso sem o botão', () => {
    const tree = render(React.createElement(Card, props({ docsRefreshDue: true, canInvalidate: false })));
    assert.ok(textOf(tree).includes('Documentação submetida há mais de 3 meses.'), 'âncora: o aviso aparece');
    assert.strictEqual(button(tree, 'Pedir documentos atualizados'), null);
});

console.log(`\n${passed} testes passaram.`);
