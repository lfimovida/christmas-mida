// LF-101106 (found in the script walk, 23/11/2026) — «Rever»: typing in
// «Pesquisar nº de proposta ou cliente...» and clicking «Apólices» straight away
// ignored the click: the list stayed on «Propostas». The search is debounced
// (350 ms): its pending request still fired after the tab's, carrying the old
// tab (no `view`), and Inertia keeps only the last visit. A second click worked.
//
// Measured in Playwright's Chromium on the real page: the visits the page asks
// Inertia for, in order. The last one is what the browser ends on.
//
// Run: `node tests/js/reviewTabAfterSearch.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

let chromium;
try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const dir = bundleDir('review-tab-search-');

// Inertia without a server: every visit is recorded with its params.
const inertiaStub = join(dir, 'inertia.jsx');
writeFileSync(inertiaStub, `
import React from 'react';
window.__visits = [];
export const Head = () => null;
export const Link = ({ children, href, method: _m, as: _as, preserveScroll: _p, preserveState: _s, ...props }) => React.createElement('a', { href, ...props }, children);
export const usePage = () => ({ props: { auth: { user: { roles: ['CEO'] } } }, url: '/' });
export const router = {
    get(url, params = {}, options = {}) { window.__visits.push({ url, params, options }); },
    visit(url) { window.__visits.push({ url, params: {} }); },
    reload() {},
    on() { return () => {}; },
};
`);
const layoutStub = join(dir, 'layout.jsx');
writeFileSync(layoutStub, `export default function AuthenticatedLayout({ children }) { return <div>{children}</div>; }`);

const entry = join(dir, 'entry.jsx');
writeFileSync(entry, `
import { createRoot } from 'react-dom/client';
import ReviewProposals from '@/Pages/Proposal/ReviewProposals';
window.route = (name) => '/__route__/' + name;
createRoot(document.getElementById('app')).render(
    <ReviewProposals auth={{ user: { id: 1, name: 'CEO' } }} businessSector={{ slug: 'insurances' }} userRole="CEO" view={null} search="" />
);
`);
const out = join(dir, 'page.js');
await build({
    entryPoints: [entry],
    outfile: out,
    bundle: true,
    format: 'iife',
    platform: 'browser',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}', 'process.env.NODE_ENV': '"production"' },
    alias: {
        '@/Layouts/AuthenticatedLayout': layoutStub,
        '@': join(root, 'resources/js'),
        '@inertiajs/react': inertiaStub,
    },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
});
const js = readFileSync(out, 'utf8');

let browser = null;
for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
    try { browser = await chromium.launch(opcoes); break; } catch { /* next */ }
}
if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}
test.after(() => browser.close());

async function openPage() {
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    // Served from an origin (not about:blank): the page reads localStorage.
    await page.route('http://review.test/', (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><html><head><meta charset="utf-8"></head><body><div id="app"></div><script>${js}</script></body></html>`,
    }));
    await page.goto('http://review.test/');
    await page.getByPlaceholder('Pesquisar nº de proposta ou cliente...').waitFor({ timeout: 5000 }).catch(() => {});
    assert.deepEqual(errors, [], 'the page renders');
    await page.getByPlaceholder('Pesquisar nº de proposta ou cliente...').waitFor({ timeout: 5000 });
    return page;
}
const visits = (page) => page.evaluate(() => window.__visits.map(({ params }) => params));

test('a click on «Apólices» right after typing ends on «Apólices», with the typed search', async () => {
    const page = await openPage();
    await page.getByPlaceholder('Pesquisar nº de proposta ou cliente...').pressSequentially('Cliente Teste Apólice');
    await page.getByRole('button', { name: 'Apólices', exact: true }).click();
    // Well past the search's debounce: anything still pending has fired by now.
    await page.waitForTimeout(800);

    const all = await visits(page);
    assert.ok(all.length >= 1, 'the tab asked for a visit');
    assert.deepEqual(all.at(-1), { search: 'Cliente Teste Apólice', view: 'policies' }, `the last visit decides the page: ${JSON.stringify(all)}`);
    await page.close();
});

test('typing alone still searches, on the tab it is on (unchanged)', async () => {
    const page = await openPage();
    await page.getByPlaceholder('Pesquisar nº de proposta ou cliente...').pressSequentially('Cliente');
    await page.waitForTimeout(800);

    assert.deepEqual(await visits(page), [{ search: 'Cliente' }]);
    await page.close();
});
