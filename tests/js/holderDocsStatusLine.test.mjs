// LF-100332 — o cartão do 1.º titular desenha-se sempre, mesmo sem ficha de
// financiamento; o pedido de documentos pertence ao processo. Quando a ficha
// foi apagada depois de o cliente submeter, aparecia «✅ Todos os documentos
// foram submetidos» por baixo da faixa laranja «Processo sem ficha de
// financiamento». A linha verde só se desenha com ficha.
//
//   node --test tests/js/holderDocsStatusLine.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    holderDocsStatusLine,
    DOCS_LINE_COMPLETE,
    DOCS_LINE_PENDING,
} from '../../resources/js/lib/processHolderIntegrity.js';

const withFicha = { id: 42, accountHolders: [{ id: 7, first_holder: true }] };

test('com ficha e documentos todos submetidos → linha verde', () => {
    // Âncora positiva: sem ela, as ausências abaixo passariam com uma função
    // que devolvesse sempre null.
    assert.equal(
        holderDocsStatusLine({ fundingProposal: withFicha, docsSubmitted: true, docsMissing: 0 }),
        DOCS_LINE_COMPLETE,
    );
});

test('sem ficha (id null) e documentos submetidos → nenhuma linha', () => {
    assert.equal(
        holderDocsStatusLine({ fundingProposal: { id: null, accountHolders: [] }, docsSubmitted: true, docsMissing: 0 }),
        null,
    );
});

test('fundingProposal ausente de todo conta como sem ficha', () => {
    assert.equal(holderDocsStatusLine({ fundingProposal: undefined, docsSubmitted: true, docsMissing: 0 }), null);
    assert.equal(holderDocsStatusLine({ docsSubmitted: true }), null);
});

test('com ficha mas sem nenhum titular e documentos submetidos → nenhuma linha', () => {
    // A mesma contradição com a faixa «Processo sem titulares» (revisão do
    // #396). A âncora positiva é o primeiro caso deste ficheiro: a mesma ficha
    // COM titular dá a linha verde.
    assert.equal(
        holderDocsStatusLine({ fundingProposal: { id: 42, accountHolders: [] }, docsSubmitted: true, docsMissing: 0 }),
        null,
    );
    assert.equal(
        holderDocsStatusLine({ fundingProposal: { id: 42 }, docsSubmitted: true, docsMissing: 0 }),
        null,
    );
});

test('a linha âmbar mantém-se com ou sem ficha: pedido por submeter, ou a faltar documentos', () => {
    for (const fp of [withFicha, { id: null, accountHolders: [] }, { id: 42, accountHolders: [] }]) {
        assert.equal(holderDocsStatusLine({ fundingProposal: fp, docsSubmitted: false, docsMissing: 0 }), DOCS_LINE_PENDING);
        assert.equal(holderDocsStatusLine({ fundingProposal: fp, docsSubmitted: true, docsMissing: 2 }), DOCS_LINE_PENDING);
    }
});

// Ligação: o helper acima só protege alguma coisa se o Detail.jsx o usar e se
// TODOS os cartões de titular receberem a ficha. Um `<HolderCard>` sem a prop
// cai no valor por omissão (null = sem ficha) e esconde a linha verde mesmo
// com ficha; um bloco de documentos que não consulte o helper volta a mostrá-la
// sem ficha.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const detailSrc = readFileSync(
    fileURLToPath(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url)),
    'utf8',
);

test('Detail.jsx: todos os <HolderCard> recebem a ficha do processo', () => {
    const cards = detailSrc.match(/<HolderCard\b[\s\S]*?\/>/g) || [];
    assert.ok(cards.length >= 2, `esperava os cartões do 1.º e do 2.º titular, encontrei ${cards.length}`);
    for (const card of cards) {
        assert.match(card, /fundingProposal=\{proposal\?\.fundingProposal\}/, `cartão sem a ficha:\n${card.slice(0, 120)}`);
    }
});

test('Detail.jsx: a frase verde só se desenha pelo ramo do helper', () => {
    assert.match(detailSrc, /const docsLine = holderDocsStatusLine\(\{ fundingProposal, docsSubmitted, docsMissing \}\)/);
    const green = detailSrc.indexOf('Todos os documentos foram submetidos');
    assert.ok(green > 0, 'a frase verde existe no Detail.jsx');
    const gate = detailSrc.lastIndexOf('docsRequestHasToken && docsLine !== null && (', green);
    assert.ok(gate > 0 && green - gate < 4000, 'o bloco de documentos tem de estar guardado por docsLine !== null');
    const branch = detailSrc.lastIndexOf('{docsLine === DOCS_LINE_PENDING ? (', green);
    assert.ok(branch > gate, 'a frase verde tem de estar no ramo «não pendente» do helper');
});
