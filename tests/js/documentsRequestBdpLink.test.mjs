// LF-100418 (LF-205) — na página pública dos documentos, o Mapa de
// Responsabilidades do Banco de Portugal leva o cliente ao formulário do BdP
// (o link das Notas da M), e diz que se entra com as credenciais do Portal das
// Finanças. Antes o subtítulo dizia só «No portal do Banco de Portugal.».
//
// Página REAL (Pages/Public/DocumentsRequest.jsx) renderizada com
// react-dom/server, com a lista do Crédito Pessoal.
//
// Correr: `node tests/js/documentsRequestBdpLink.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadPage } from './renderPage.mjs';

const DocumentsRequest = await loadPage('Public/DocumentsRequest.jsx');

const slot = { holder_id: 1, holder_label: '1.º Titular', holder_name: 'Ana Sousa', uploaded: [] };
const doc = (id, order, title, subtitle) => ({ id, order, title, subtitle, is_required: true, is_per_holder: true, slots: [slot] });

const html = renderToStaticMarkup(
    React.createElement(DocumentsRequest, {
        token: 't',
        financingType: 'Crédito Pessoal',
        isSubmitted: false,
        isApproved: false,
        canSubmit: false,
        hasPending: true,
        firstHolder: { name: 'Ana Sousa' },
        hasSecondHolder: false,
        requiredDocuments: [
            doc(19, 1, 'Cartão de Cidadão', 'Atualizado e legível.'),
            doc(20, 2, 'Declaração de IRS + Nota de Liquidação', 'Disponível no Portal das Finanças.'),
            doc(25, 3, 'Mapa de Responsabilidades do Banco de Portugal', 'No portal do Banco de Portugal.'),
        ],
    }),
);

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  ok -', name); };

// O bloco do Mapa BdP: do título até ao título seguinte (ou ao fim).
const bloco = (titulo) => {
    const i = html.indexOf(titulo);
    assert.ok(i > 0, `âncora: «${titulo}» está na página`);
    return html.slice(i, i + 4000);
};

test('o Mapa de Responsabilidades tem a ligação ao formulário do Banco de Portugal', () => {
    const b = bloco('Mapa de Responsabilidades do Banco de Portugal');
    assert.ok(b.includes('No portal do Banco de Portugal.'), 'âncora: o subtítulo continua lá');
    assert.match(b, /href="https:\/\/www\.bportugal\.pt\/area-cidadao\/formulario\/227"/, 'falta a ligação ao formulário do BdP');
    assert.match(b, /target="_blank" rel="noopener noreferrer"/, 'a ligação abre noutro separador, sem opener');
    assert.ok(b.includes('credenciais do Portal das Finanças'), 'falta dizer que se entra com as credenciais das Finanças');
});

test('a declaração de IRS diz que se descarrega no Portal das Finanças', () => {
    const b = bloco('Declaração de IRS + Nota de Liquidação');
    assert.ok(b.includes('Como obter este documento'), 'o IRS ganhou as instruções');
    assert.match(b, /href="https:\/\/www\.portaldasfinancas\.gov\.pt"/);
});

test('o Cartão de Cidadão não ganhou instruções (só os documentos dos portais as têm)', () => {
    const i = html.indexOf('Cartão de Cidadão');
    const j = html.indexOf('Declaração de IRS + Nota de Liquidação');
    assert.ok(i > 0 && j > i, 'âncora: os dois títulos, por esta ordem');
    assert.ok(!html.slice(i, j).includes('Como obter este documento'));
});

console.log(`\n${passed} testes passaram.`);
