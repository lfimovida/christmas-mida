// LF-101106 (found in the script walk, 23/11/2026) — «Rever»: typing in
// «Pesquisar nº de proposta ou cliente...» and clicking «Apólices» straight away
// ignored the click: the list stayed on «Propostas». The search is debounced
// (350 ms): its pending request still fired after the tab's, carrying the old
// tab (no `view`), and Inertia keeps only the last visit. A second click worked.
// Every control of the page that sends its own visit had the same race (the
// filters, the date range and its reset, the notices' shortcuts, the cards and
// the policy rows): used within 350 ms of typing, it was undone.
//
// Measured in Playwright's Chromium on the real page, with the page's clock
// held still while typing and clicking (then run well past the debounce): the
// visits the page asks Inertia for, in order. The last one is what the browser
// ends on.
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
// As Inertia's Link: the page's own onClick first, then the visit.
export const Link = ({ children, href, onClick, method: _m, as: _as, preserveScroll: _p, preserveState: _s, ...props }) =>
    React.createElement('a', { href, ...props, onClick: (e) => { onClick?.(e); e.preventDefault(); window.__visits.push({ url: href, params: {} }); } }, children);
export const usePage = () => ({ props: { auth: { user: { roles: ['CEO'] } } }, url: '/' });
export const router = {
    get(url, params = {}) { window.__visits.push({ url, params }); },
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
    <ReviewProposals auth={{ user: { id: 1, name: 'CEO' } }} businessSector={{ slug: 'insurances' }} userRole="CEO" view={null} search="" {...window.__PROPS__} />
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

const PROPOSALS_BOX = 'Pesquisar nº de proposta ou cliente...';
const POLICIES_BOX = 'Pesquisar nº de apólice ou cliente...';

async function openPage(props = {}, { table = false } = {}) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    // Time stands still until the test runs it: the debounce fires only when told to.
    await page.clock.install({ time: new Date('2026-11-15T10:00:00Z') });
    await page.addInitScript(([p, t]) => {
        window.__PROPS__ = p;
        if (t) localStorage.setItem('policyDisplayMode', 'table');
    }, [props, table]);
    // Served from an origin (not about:blank): the page reads localStorage.
    await page.route('http://review.test/', (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><html><head><meta charset="utf-8"></head><body><div id="app"></div><script>${js}</script></body></html>`,
    }));
    await page.goto('http://review.test/');
    const box = props.view === 'policies' ? POLICIES_BOX : PROPOSALS_BOX;
    await page.getByPlaceholder(box).waitFor({ timeout: 5000 }).catch(() => {});
    assert.deepEqual(errors, [], 'the page renders');
    return { page, box: page.getByPlaceholder(box) };
}
const visits = (page) => page.evaluate(() => window.__visits);

/** Type, use the control at once, let any debounce fire: the last visit must be the control's. */
async function raceCase({ props = {}, table = false, typed = 'Cliente Teste Apólice', act, last }) {
    const { page, box } = await openPage(props, { table });
    await box.click();
    await box.press('End');
    await box.pressSequentially(typed);
    await act(page);
    await page.clock.runFor(2000);
    const all = await visits(page);
    assert.ok(all.length >= 1, 'the control asked for a visit');
    assert.deepEqual(all.at(-1), last, `the last visit decides the page: ${JSON.stringify(all)}`);
    await page.close();
}
// A SimpleDropdown's button reads its selected option («Todos», «Todos os Consultores»).
const dropdown = (page, label) => page.locator('button[aria-expanded]').filter({ hasText: new RegExp(`^${label}$`) });
const review = (params) => ({ url: '/__route__/proposal.review', params });
const S = 'Cliente Teste Apólice';

test('a click on «Apólices» right after typing ends on «Apólices», with the typed search', () => raceCase({
    act: (page) => page.getByRole('button', { name: 'Apólices', exact: true }).click(),
    last: review({ search: S, view: 'policies' }),
}));

test('«Estado Proposta» right after typing keeps the status and the search', () => raceCase({
    props: { statuses: [{ id: 7, name: 'Pendente Teste' }] },
    act: async (page) => {
        await dropdown(page, 'Todos').click();
        await page.getByRole('button', { name: 'Pendente Teste' }).click();
    },
    last: review({ status_id: 7, search: S }),
}));

test('«Consultor» right after typing keeps the consultant and the search', () => raceCase({
    props: { users: [{ id: 5, name: 'Rui Consultor' }] },
    act: async (page) => {
        await dropdown(page, 'Todos os Consultores').click();
        await page.getByRole('button', { name: 'Rui Consultor' }).click();
    },
    last: review({ user_id: 5, search: S }),
}));

test('«Estado Apólice» right after typing keeps the policy status and the search', () => raceCase({
    props: { view: 'policies', policyStatuses: [{ id: 3, name: 'Ativa Teste' }] },
    act: async (page) => {
        await dropdown(page, 'Todos').click();
        await page.getByRole('button', { name: 'Ativa Teste' }).click();
    },
    last: review({ search: S, policy_status_id: 3, view: 'policies' }),
}));

test('the date range right after typing keeps the range and the search', () => raceCase({
    act: async (page) => {
        await page.getByRole('button', { name: '01/11/2026 - 30/11/2026' }).click();
        const day = (n) => page.locator('.rdrDay:not(.rdrDayPassive)').filter({ hasText: new RegExp(`^${n}$`) }).first();
        await day(10).click();
        await day(12).click();
    },
    last: review({ start_date: '2026-11-10', end_date: '2026-11-12', search: S }),
}));

test('«Repor mês atual» right after typing keeps the reset and the search', () => raceCase({
    props: { isDefaultDateRange: false, isCurrentMonthRange: false, startDate: '2026-01-01', endDate: '2026-01-31' },
    act: (page) => page.getByRole('button', { name: 'Repor mês atual' }).click(),
    last: review({ search: S }),
}));

test('«Ver no separador Apólices» right after typing opens the policies with the typed search', () => raceCase({
    props: { search: 'Cliente', searchProposalsInPoliciesCount: 1 },
    typed: ' Teste',
    act: (page) => page.getByRole('button', { name: 'Ver no separador Apólices' }).click(),
    last: review({ search: 'Cliente Teste', view: 'policies' }),
}));

test('«Mostrar todas» right after typing shows them all (it never carried the search)', () => raceCase({
    props: { view: 'policies', hiddenPoliciesCount: 2 },
    act: (page) => page.getByRole('button', { name: 'Mostrar todas' }).click(),
    last: review({ start_date: '2000-01-01', end_date: '2100-12-31', view: 'policies' }),
}));

test('a proposal card right after typing opens it', () => raceCase({
    props: { proposals: [{ id: 42, business_sector_id: 1, client_name: 'Cliente Teste Apólice', status: { slug: 'insurance-pending-validation', name: 'Pendente' } }] },
    act: (page) => page.locator('a[href="/__route__/proposal.review-insurance-specific"]').click(),
    last: { url: '/__route__/proposal.review-insurance-specific', params: {} },
}));

test('a policy row (table view) right after typing opens it', () => raceCase({
    props: { view: 'policies', policies: [{ id: 9, proposal_id: 42, number: 'AP-9', client_name: 'Cliente Teste Apólice', policy_status: { slug: 'active', name: 'Ativa' } }] },
    table: true,
    act: (page) => page.getByRole('cell', { name: 'AP-9' }).click(),
    last: { url: '/__route__/proposal.review-insurance-specific', params: {} },
}));

test('typing alone still searches, on the tab it is on (unchanged)', async () => {
    const { page, box } = await openPage();
    await box.pressSequentially('Cliente');
    await page.clock.runFor(2000);
    assert.deepEqual(await visits(page), [review({ search: 'Cliente' })]);
    await page.close();
});
