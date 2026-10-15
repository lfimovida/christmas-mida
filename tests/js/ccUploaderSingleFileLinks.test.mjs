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
import { render } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';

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

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  ok -', name); };

for (const [type, label] of [['titulo_residencia', 'Título de Residência'], ['passport', 'Passaporte'], ['other', 'Outro']]) {
    test(`a stored «${label}» offers «Ver» and «Descarregar» for that document`, () => {
        const tree = render(React.createElement(CCUploader, reviewProps(type, stored(1909, 'RESIDENCIA.pdf'))));
        assert.ok(textOf(tree).includes('RESIDENCIA.pdf'), 'stored document is not shown');
        assert.deepEqual(links(tree), [
            { href: '/documentos/cc/1909/visualizar', text: 'Ver' },
            { href: '/documentos/cc/1909/descarregar', text: 'Descarregar' },
        ], `a stored «${label}» has no way to be opened`);
    });
}

test('a stored Cartão de Cidadão still offers both links per side', () => {
    const tree = render(React.createElement(CCUploader, reviewProps('cc', stored(10, 'frente.pdf'), stored(11, 'verso.pdf'))));
    assert.deepEqual(links(tree).map((l) => l.href), [
        '/documentos/cc/10/visualizar', '/documentos/cc/10/descarregar',
        '/documentos/cc/11/visualizar', '/documentos/cc/11/descarregar',
    ]);
});

test('a wizard (session) upload has no stored document, so no links', () => {
    const props = { ...reviewProps('passport', { name: 'passaporte.pdf', size: 1024, isPdf: true }), proposalId: null, titularId: null };
    const tree = render(React.createElement(CCUploader, props));
    assert.ok(textOf(tree).includes('passaporte.pdf'));
    assert.deepEqual(links(tree), []);
});

console.log(`ccUploaderSingleFileLinks: ${passed} passed`);
