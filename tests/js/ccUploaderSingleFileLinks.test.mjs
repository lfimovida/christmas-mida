// LF-1495 — a single-file identity document (passport, residence permit, other)
// must be openable, like the Cartão de Cidadão.
//
//   node tests/js/ccUploaderSingleFileLinks.test.mjs
//
// On an insurance proposal without a policy, the review page renders CCUploader
// with the titular's stored document. The CC front/back blocks offered «Ver» /
// «Descarregar»; the single-file block showed only the name, the size and
// «Substituir ficheiro», although the server sends view_url / download_url for
// it. The client could not open a «Título de Residência» PDF.
import assert from 'node:assert/strict';
import React from 'react';
import { act, render } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

globalThis.window = globalThis.window ?? { localStorage: { getItem: () => null, setItem() {} } };
// react-dropzone listens on window/document; sonner dismisses toasts on a frame.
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

const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));

function links(tree) {
    const out = [];
    (function walk(node) {
        for (const child of node.children ?? []) {
            if (child.type === 'a') out.push({ href: child.props.href, text: textOf(child).trim() });
            walk(child);
        }
    })(tree);
    return out;
}

const stored = (id, name) => ({
    id,
    name,
    size: 78264,
    view_url: `/documentos/cc/${id}/visualizar`,
    download_url: `/documentos/cc/${id}/descarregar`,
});

// The review page passes the single document in existingFront (ProposalsController).
const reviewProps = (documentType, existingFront, existingBack = null) => ({
    titularName: 'Titular',
    titularType: 'policyholder',
    titularIndex: 0,
    proposalId: 299,
    titularId: 1,
    documentType,
    existingFront,
    existingBack,
    canDelete: false,
});

function find(node, type, text) {
    for (const child of node.children ?? []) {
        if (child.type === type && textOf(child).trim() === text) return child;
        const deeper = find(child, type, text);
        if (deeper) return deeper;
    }
    return null;
}

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('  ok -', name); };

for (const [type, label] of [['titulo_residencia', 'Título de Residência'], ['passport', 'Passaporte'], ['other', 'Outro']]) {
    await test(`a stored «${label}» offers «Ver» and «Descarregar» for that document`, () => {
        const tree = render(React.createElement(CCUploader, reviewProps(type, stored(1909, 'RESIDENCIA.pdf'))));
        assert.ok(textOf(tree).includes('RESIDENCIA.pdf'), 'stored document is not shown');
        assert.deepEqual(links(tree), [
            { href: '/documentos/cc/1909/visualizar', text: 'Ver' },
            { href: '/documentos/cc/1909/descarregar', text: 'Descarregar' },
        ], `a stored «${label}» has no way to be opened`);
    });
}

await test('a stored Cartão de Cidadão still offers both links per side', () => {
    const tree = render(React.createElement(CCUploader, reviewProps('cc', stored(10, 'frente.pdf'), stored(11, 'verso.pdf'))));
    assert.deepEqual(links(tree).map((l) => l.href), [
        '/documentos/cc/10/visualizar', '/documentos/cc/10/descarregar',
        '/documentos/cc/11/visualizar', '/documentos/cc/11/descarregar',
    ]);
});

// «Substituir ficheiro» on a stored document opens the dropzone for the new file
// (the upload endpoint replaces the row). It must not tell the parent: the
// review page's onRemove reloads titularsForCC, the stored file comes back in
// existingFront and the click looks like it did nothing — the CC sides already
// avoid this; the single slot did not.
for (const [type, existingFront, existingBack] of [
    ['passport', stored(1909, 'PASSAPORTE.pdf'), null],
    ['cc', stored(10, 'frente.pdf'), stored(11, 'verso.pdf')],
]) {
    await test(`«Substituir ficheiro» on a stored ${type} opens the upload zone without reloading the stored file back`, async () => {
        const removed = [];
        const props = { ...reviewProps(type, existingFront, existingBack), onRemove: (side) => removed.push(side) };
        const tree = render(React.createElement(CCUploader, props));
        const button = find(tree, 'button', 'Substituir ficheiro');
        assert.ok(button, '«Substituir ficheiro» not rendered');
        await act(async () => { await button.props.onClick(); });
        assert.deepEqual(removed, [], 'the parent was told to reload, which restores the stored file');
        assert.ok(textOf(tree).includes('Clique ou arraste para carregar'), 'upload zone did not open');
    });
}

await test('a wizard (session) upload has no stored document, so no links', () => {
    const props = { ...reviewProps('passport', { name: 'passaporte.pdf', size: 1024, isPdf: true }), proposalId: null, titularId: null };
    const tree = render(React.createElement(CCUploader, props));
    assert.ok(textOf(tree).includes('passaporte.pdf'));
    assert.deepEqual(links(tree), []);
});

// LF-101110 — a CC uploaded next to a passport on the insurance review: the page
// renders the CC uploader embedded inside the passport's box (children). Both
// documents show as what they are, under one name line.
await test('a CC embedded in the passport\'s box shows both documents under one name line', () => {
    const cc = React.createElement(CCUploader, { ...reviewProps('cc', stored(10, 'frente.pdf'), null), embedded: true });
    const tree = render(React.createElement(CCUploader, reviewProps('passport', stored(1909, 'PASSAPORTE.pdf')), cc));
    const text = textOf(tree);
    assert.ok(text.includes('PASSAPORTE.pdf') && text.includes('frente.pdf'), 'one of the two documents is missing');
    assert.ok(text.includes('Passaporte') && text.includes('Cartão de Cidadão'), 'each document names its type');
    assert.ok(text.includes('Frente do CC') && text.includes('Verso do CC'), 'the CC has its two slots');
    assert.equal(text.split('(Documento de Identificação)').length - 1, 1, 'the embedded CC repeats the name line');
    assert.deepEqual(links(tree).map((l) => l.href), [
        '/documentos/cc/1909/visualizar', '/documentos/cc/1909/descarregar',
        '/documentos/cc/10/visualizar', '/documentos/cc/10/descarregar',
    ]);
});

// The section lists passports, residence permits and «Outro» too, so its title
// names the category, not the Cartão de Cidadão.
for (const page of ['ReviewInsuranceProposal.jsx', 'ReviewFundingProposal.jsx']) {
    await test(`${page}: the identity documents section is titled «Documentos de Identificação»`, () => {
        const src = readFileSync(join(dirname(fileURLToPath(import.meta.url)), '../../resources/js/Pages/Proposal', page), 'utf8');
        assert.match(src, /<h2[^>]*>\s*Documentos de Identificação\s*<\/h2>/);
        assert.doesNotMatch(src, /<h2[^>]*>\s*Cartões de Cidadão\s*<\/h2>/);
    });
}

console.log(`ccUploaderSingleFileLinks: ${passed} passed`);
