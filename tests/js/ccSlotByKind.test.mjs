// LF-100415 (seguimento) — o slot do Cartão de Cidadão reconhece-se pela
// chave do pedido (is_cc_slot, vinda de funding_required_documents.kind) e não
// pelo título, que se edita em Admin → Documentos obrigatórios. Um pedido
// renomeado continua a desenhar-se por lados (frente/verso); um pedido
// qualquer com o título antigo, sem a chave, é uma categoria normal.
//
// Correr: `node tests/js/ccSlotByKind.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { render } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';

globalThis.window = globalThis.window ?? { localStorage: { getItem: () => null, setItem() {} } };

const mod = await loadModule('Components/ProcessManagement/ClientSubmittedDocsCard.jsx');
const Card = mod.default;

const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));

const props = (category) => ({
    proposalId: 186,
    canManage: true,
    canManageIdentity: true,
    showSubmissionChrome: false, // antes da submissão: a identificação desenha-se por lados
    groups: [{ label: '1.º Titular', holderId: 1, identityType: 'cc', categories: [category] }],
});

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  ok -', name); };

test('pedido renomeado com a chave do CC: desenha-se por lados', () => {
    const tree = render(React.createElement(Card, props({
        id: 1, title: 'Documento de identificação (frente e verso)', is_cc_slot: true, category_status: 'nao_submetido', files: [],
    })));
    const text = textOf(tree);
    assert.ok(text.includes('Frente do CC'), 'o slot da frente aparece');
    assert.ok(text.includes('Verso do CC'), 'o slot do verso aparece');
});

test('o título antigo sem a chave é uma categoria como as outras', () => {
    const tree = render(React.createElement(Card, props({
        id: 2, title: 'Cartão de Cidadão', is_cc_slot: false, category_status: 'pending',
        files: [{ id: 77, name: 'ficheiro.pdf', label: 'ficheiro.pdf', review_status: 'pending' }],
    })));
    const text = textOf(tree);
    assert.ok(text.includes('ficheiro.pdf'), 'âncora: a categoria é desenhada, com o ficheiro');
    assert.ok(!text.includes('Frente do CC'), 'sem a chave não há slots por lado');
});

console.log(`ccSlotByKind: ${passed} passed`);
