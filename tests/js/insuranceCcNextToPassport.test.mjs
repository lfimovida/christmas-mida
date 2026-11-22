// LF-101110 — a Cartão de Cidadão added next to a passport on the insurance review.
//
//   node tests/js/insuranceCcNextToPassport.test.mjs
//
// Ricardo, 20/11/2026: one box per person, the existing document under its real name
// and the CC under «Cartão de Cidadão (adicionado)», for editors (CCUploader) and for
// read-only viewers (CCDocumentDisplay). The credit page's CCDocumentDisplay is unchanged.
import assert from 'node:assert/strict';
import React from 'react';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { render } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';

globalThis.window = globalThis.window ?? { localStorage: { getItem: () => null, setItem() {} } };
globalThis.window.addEventListener ??= () => {};
globalThis.window.removeEventListener ??= () => {};
const inertNode = () => ({ appendChild() {}, setAttribute() {}, style: {}, styleSheet: null });
globalThis.document ??= {
    head: inertNode(),
    createElement: inertNode,
    createTextNode: () => ({}),
    getElementsByTagName: () => [inertNode()],
    addEventListener() {},
    removeEventListener() {},
};
globalThis.requestAnimationFrame = globalThis.requestAnimationFrame ?? ((fn) => setTimeout(fn, 0));

const CCUploader = (await loadModule('Components/Proposals/CCUploader.jsx')).default;
const CCDocumentDisplay = (await loadModule('Components/Proposals/CCDocumentDisplay.jsx')).default;

const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const all = (node, test, out = []) => {
    for (const child of node.children ?? []) {
        if (test(child)) out.push(child);
        all(child, test, out);
    }
    return out;
};
const count = (text, part) => text.split(part).length - 1;

const stored = (id, name, extra = {}) => ({ id, name, size: 2048, view_url: `/documentos/cc/${id}/visualizar`, download_url: `/documentos/cc/${id}/descarregar`, ...extra });
const uploaderProps = (documentType, existingFront, existingBack = null) => ({
    titularName: 'Diana', titularType: 'insured_person', titularIndex: 1, proposalId: 421, titularId: 7,
    documentType, existingFront, existingBack, canDelete: true,
});

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('  ok -', name); };

await test('editor: the passport and the added CC each sit under their own sub-heading, with no loose «Tipo de Documento»', () => {
    const cc = React.createElement(CCUploader, {
        ...uploaderProps('cc', stored(10, 'frente.jpg')), embedded: true,
        heading: 'Cartão de Cidadão (adicionado)', headingNote: 'Carregue a frente e o verso. O passaporte mantém-se guardado.',
    });
    const tree = render(React.createElement(CCUploader, { ...uploaderProps('passport', stored(9, 'passaporte.pdf')), heading: 'Passaporte' }, cc));
    const headings = all(tree, (n) => n.type === 'h3').map((n) => textOf(n));
    assert.deepEqual(headings, ['Passaporte', 'Cartão de Cidadão (adicionado)']);
    const text = textOf(tree);
    assert.equal(count(text, 'Tipo de Documento'), 0, 'a «Tipo de Documento» line is left over');
    assert.ok(text.includes('O passaporte mantém-se guardado.'), 'the note under the CC sub-heading is missing');
    assert.equal(count(text, '(Documento de Identificação)'), 1, 'the person is named once');
});

await test('editor: each CC side\'s bin button says what it deletes', () => {
    const tree = render(React.createElement(CCUploader, uploaderProps('cc', stored(10, 'frente.jpg'), stored(11, 'verso.jpg'))));
    const labels = all(tree, (n) => n.type === 'button' && n.props['aria-label']).map((n) => n.props['aria-label']);
    assert.deepEqual(labels, ['Apagar frente do Cartão de Cidadão', 'Apagar verso do Cartão de Cidadão']);
});

await test('editor: without a heading the uploader is as before («Tipo de Documento» + its type)', () => {
    const text = textOf(render(React.createElement(CCUploader, uploaderProps('passport', stored(9, 'passaporte.pdf')))));
    assert.ok(text.includes('Tipo de Documento') && text.includes('Passaporte'));
});

const passport = { id: 9, name: 'passaporte.pdf', size: 193, identity_document_type: 'passport', document_side: 'single' };
const ccFront = { id: 10, name: 'frente.jpg', size: 2048, identity_document_type: 'cc', document_side: 'front' };
const ccBack = { id: 11, name: 'verso.jpg', size: 2048, identity_document_type: 'cc', document_side: 'back' };

await test('read-only: one box for the person, the passport first and the CC under «Cartão de Cidadão (adicionado)»', () => {
    const tree = render(React.createElement(CCDocumentDisplay, {
        documents: [passport], addedCcDocuments: [ccFront, ccBack], titularName: 'Diana Primeira', titularType: 'insured_person', proposalId: 421,
    }));
    const text = textOf(tree);
    assert.equal(count(text, 'Diana Primeira'), 1, 'the person is shown twice');
    assert.deepEqual(all(tree, (n) => n.type === 'h3').map((n) => textOf(n)), ['Passaporte', 'Cartão de Cidadão (adicionado)']);
    assert.ok(text.includes('(Documento Sensível)'));
    assert.ok(text.indexOf('passaporte.pdf') < text.indexOf('frente.jpg') && text.indexOf('frente.jpg') < text.indexOf('verso.jpg'));
    assert.ok(text.includes('Frente do CC') && text.includes('Verso do CC'));
    assert.ok(!text.includes('Cartão de Cidadão enviado pelo cliente'), 'the CC must not land in the «extra» list');
});

await test('read-only without an added CC (and on the credit page) is unchanged', () => {
    const text = textOf(render(React.createElement(CCDocumentDisplay, { documents: [passport], titularName: 'Titular', titularType: 'account_holder' })));
    assert.ok(text.includes('(Passaporte - Documento Sensível)'));
    assert.ok(!text.includes('(adicionado)'));
});

const page = readFileSync(join(dirname(fileURLToPath(import.meta.url)), '../../resources/js/Pages/Proposal/ReviewInsuranceProposal.jsx'), 'utf8');

await test('page: the read-only view passes the CC as added to the same box', () => {
    assert.match(page, /addedCcDocuments=\{both \? cc : \[\]\}/);
});

await test('page: the pointer to «Ler dados do CC» follows the RGPD card\'s own can_read_cc for that person', () => {
    assert.match(page, /const pointsToReading = !!\(live\(ccNext\?\.front\) && rgpdRow\?\.can_read_cc\);/);
    assert.match(page, /\{pointsToReading && \(/);
});

await test('page: the uploads keep the page state, so a refusal does not close the CC slots', () => {
    assert.equal(count(page, 'keepPageState'), 2);
    assert.match(page, /aria-controls=\{ccRegionId\}/);
});

console.log(`insuranceCcNextToPassport: ${passed} passed`);
