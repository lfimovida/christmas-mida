// LF-100384 — the real-estate module no longer uses the browser's own dialogs.
//
// 1. No window.confirm / window.prompt / window.alert is left in the process
//    detail, its cards, the process list or the owner's public pages: they
//    all go through the platform modal (Components/AskDialog.jsx).
// 2. File inputs in those screens say «Escolher ficheiro» / «Nenhum ficheiro
//    escolhido» (pt-PT), whatever the browser's language, and show the chosen
//    file's name when the page keeps it.
// 3. The public pages that ask for a file render with it.
//
// Run: `node tests/js/realEstateNoBrowserDialogs.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadComponent, loadModule, loadPage, plain } from './renderPage.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const js = (p) => join(root, 'resources/js', p);

const SOURCES = [
    ...readdirSync(js('Components/RealEstateProcesses')).filter((f) => f.endsWith('.jsx')).map((f) => `Components/RealEstateProcesses/${f}`),
    'Pages/RealEstateProcesses/Detail.jsx',
    'Pages/RealEstateProcesses/List.jsx',
    'Pages/Public/RealEstateRgpdConsent.jsx',
    'Pages/Public/RealEstatePropertyDocuments.jsx',
    'Pages/Public/RealEstateCpcvSignature.jsx',
    'Pages/Public/RealEstateListingContract.jsx',
];

test('no browser dialog is left in the real-estate screens', () => {
    const offenders = SOURCES.flatMap((p) => {
        const src = readFileSync(js(p), 'utf8');
        return [...src.matchAll(/(?<![\w.])(?:window\.)?(?:confirm|prompt|alert)\(/g)].map((m) => `${p}: ${m[0]}`);
    });
    assert.deepStrictEqual(offenders, []);
});

test('no visible native file input is left in the real-estate screens', () => {
    const offenders = SOURCES.flatMap((p) => {
        const src = readFileSync(js(p), 'utf8');
        // A native <input type="file"> is only allowed hidden behind our own button.
        return [...src.matchAll(/<input\b[^>]*?type="file"[^>]*?>/gs)]
            .filter((m) => !/className="(?:hidden|sr-only)/.test(m[0]))
            .map((m) => `${p}: ${m[0].slice(0, 60)}`);
    });
    assert.deepStrictEqual(offenders, []);
});

const FileInput = await loadComponent('Components/FileInput.jsx');

test('the file input speaks pt-PT and names the chosen file', () => {
    const empty = plain(renderToStaticMarkup(React.createElement(FileInput, { accept: '.pdf' })));
    assert.match(empty, /Escolher ficheiro/);
    assert.match(empty, /Nenhum ficheiro escolhido/);
    assert.doesNotMatch(empty, /Choose File|No file chosen/);

    // The native input would announce «No file chosen» to a screen reader:
    // it is out of the accessibility tree, and our button is the control.
    const raw = renderToStaticMarkup(React.createElement(FileInput, { accept: '.pdf' }));
    assert.match(raw, /<input[^>]*type="file"[^>]*tabindex="-1"[^>]*aria-hidden="true"/);
    assert.match(raw, /<button[^>]*type="button"[^>]*aria-describedby="[^"]+-name"[^>]*>Escolher ficheiro<\/button>/);

    const chosen = plain(renderToStaticMarkup(React.createElement(FileInput, { file: { name: 'cpcv-assinado.pdf' } })));
    assert.match(chosen, /cpcv-assinado\.pdf/);
    assert.doesNotMatch(chosen, /Nenhum ficheiro escolhido/);
});

test('the owner\'s public pages render the pt-PT file button', async () => {
    const CpcvSignature = await loadPage('Public/RealEstateCpcvSignature.jsx');
    const ListingContract = await loadPage('Public/RealEstateListingContract.jsx');
    for (const [Page, props] of [
        [CpcvSignature, { state: 'pending', token: 't', recipientName: 'Ana' }],
        [CpcvSignature, { state: 'received', token: 't', recipientName: 'Ana', uploadedName: 'a.pdf' }],
        [ListingContract, { state: 'pending', token: 't', clientName: 'Ana' }],
    ]) {
        const html = plain(renderToStaticMarkup(React.createElement(Page, props)));
        assert.match(html, /Escolher ficheiro/, `${props.state}`);
        assert.match(html, /Nenhum ficheiro escolhido/, `${props.state}`);
    }
});

const { nifError, initialNif } = await loadModule('Components/RealEstateProcesses/OffersCard.jsx');

test('the registration NIF follows the server rule, and a stored NIF opens in that shape', () => {
    assert.strictEqual(nifError('', false), null);
    assert.strictEqual(nifError('123456789', false), null);
    assert.match(nifError('12345678', false), /9 dígitos/);
    assert.strictEqual(nifError('ES12345678Z', true), null);
    assert.match(nifError('AB12', true), /entre 5 e 20/);
    assert.match(nifError('PT-123456', true), /entre 5 e 20/);

    // Saved as free text by editing the offer: it opens valid, not blocking.
    assert.deepStrictEqual(initialNif('123 456 789'), { nif: '123456789', foreign: false });
    assert.deepStrictEqual(initialNif('pt-123456'), { nif: 'PT123456', foreign: true });
    assert.deepStrictEqual(initialNif(null), { nif: '', foreign: false });
    for (const stored of ['123 456 789', 'pt-123456']) {
        const { nif, foreign } = initialNif(stored);
        assert.strictEqual(nifError(nif, foreign), null, stored);
    }

    // A mistyped Portuguese NIF (digits, but not 9) is not passed off as a
    // foreign one: it opens as Portuguese and the 9-digit error shows.
    for (const stored of ['12345678', '1234567890', '123 456 78']) {
        const { nif, foreign } = initialNif(stored);
        assert.strictEqual(foreign, false, stored);
        assert.match(nifError(nif, foreign), /9 dígitos/, stored);
    }
});
