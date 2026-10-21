// LF-100418 (MEDIUM-1 da revisão do #211, LF-299) — o aviso «Documentação
// submetida há mais de 3 meses» só sinalizava. Agora, a quem pode invalidar:
//   - diz o caminho (Invalidar cada documento desatualizado, que manda ao
//     cliente o email de devolução com o motivo) e dá um botão que leva à
//     lista (só isso: não envia nada, e o nome di-lo);
//   - o «Invalidar» abre com a justificação do prazo já escrita (editável),
//     também nos documentos seguintes: o 1.º Invalidar reabre a documentação
//     e o aviso some, mas a devolução em curso leva o motivo do prazo.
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

const mod = await loadModule('Components/ProcessManagement/ClientSubmittedDocsCard.jsx', { stubModal: true });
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
    assert.ok(button(tree, 'Ver documentos a invalidar'), 'o aviso tem o botão de ação');

    // O botão do aviso leva à lista: o cabeçalho da lista recebe o scroll.
    let alvo = null;
    walk(tree, (n) => {
        if (!alvo && n.type === 'div' && (n.children ?? []).some((c) => c.type === 'span' && textOf(c) === 'Ações')) alvo = n;
    });
    assert.ok(alvo, 'âncora: o cabeçalho da lista existe');
    let scrolls = 0;
    let focos = 0;
    alvo.scrollIntoView = () => { scrolls++; };
    alvo.focus = () => { focos++; };
    assert.strictEqual(alvo.props.tabIndex, -1, 'o cabeçalho da lista aceita foco programático');
    button(tree, 'Ver documentos a invalidar').props.onClick();
    assert.strictEqual(scrolls, 1, 'o botão do aviso leva ao cabeçalho da lista');
    assert.strictEqual(focos, 1, 'e leva também o foco (teclado / leitor de ecrã)');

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

test('depois do 1.º Invalidar (devolvida, aviso já sem prazo) os seguintes abrem com o mesmo motivo', () => {
    const devolvida = (nota) => props({
        docsRefreshDue: false,
        docsApproved: false,
        showSubmissionChrome: false,
        returnedAt: '29-09-2026 22:10',
        returnedNote: nota,
        groups: [{
            label: '1.º Titular — Ana Sousa',
            holderId: 1,
            categories: [{
                id: 24, title: 'Extratos bancários', category_status: 'aprovado',
                files: [{ id: 902, name: 'extrato-junho.pdf', review_status: 'approved' }],
            }],
        }],
    });

    let tree = render(React.createElement(Card, devolvida(`Recibos de vencimento — recibo-junho.pdf: ${NOTE}`)));
    let inv = button(tree, 'Invalidar');
    assert.ok(inv, 'âncora: na devolução o documento ainda validado tem o Invalidar');
    act(() => inv.props.onClick());
    assert.strictEqual(textarea(tree)?.props.value, NOTE, 'a ronda de renovação continua a preencher o motivo');

    // Uma devolução por outro motivo não herda o texto do prazo.
    tree = render(React.createElement(Card, devolvida('Recibos de vencimento — recibo-junho.pdf: ilegível')));
    inv = button(tree, 'Invalidar');
    assert.ok(inv, 'âncora: o Invalidar existe');
    act(() => inv.props.onClick());
    assert.strictEqual(textarea(tree)?.props.value, '', 'devolução por outro motivo: justificação vazia');
});

test('quem não pode invalidar vê o aviso sem o botão', () => {
    const tree = render(React.createElement(Card, props({ docsRefreshDue: true, canInvalidate: false })));
    assert.ok(textOf(tree).includes('Documentação submetida há mais de 3 meses.'), 'âncora: o aviso aparece');
    assert.strictEqual(button(tree, 'Ver documentos a invalidar'), null);
});

console.log(`\n${passed} testes passaram.`);
