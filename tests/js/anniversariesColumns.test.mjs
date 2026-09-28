// LF-348 — Aniversários: a área foi limpa a pedido do cliente. A coluna
// «Lembrete (dia útil)» repetia a data do aniversário em quase todas as linhas;
// a data do lembrete antecipado passa a ser um selo só nas linhas em que difere.
// O «Contacto Consultor» passa para debaixo do nome do consultor.
//
// Assere o HTML REAL da página.
//
// Correr: `node tests/js/anniversariesColumns.test.mjs`.
// As datas formatam-se no fuso do browser (new Date('YYYY-MM-DD')); o teste
// fixa o dos utilizadores para não depender do fuso da máquina que o corre.
process.env.TZ = 'Europe/Lisbon';
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { plain } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.route = (name) => `/__route__/${name}`;

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'anniversaries-'));
const inertiaStub = join(dir, 'inertia-stub.js');
writeFileSync(inertiaStub, `
import React from 'react';
export const router = { get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`);
const layoutStub = join(dir, 'layout-stub.jsx');
writeFileSync(layoutStub, `export default function Layout({ children }) { return children; }`);

const out = join(dir, 'page.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Reminders/Anniversaries.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
    plugins: [{
        name: 'layout-stub',
        setup(b) {
            b.onResolve({ filter: /Layouts\/GenericResponsibilityLayout$/ }, () => ({ path: layoutStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.svg': 'dataurl', '.png': 'dataurl' },
});

const page = await import(pathToFileURL(out).href);
const Anniversaries = page.default;

const row = (over) => ({
    name: 'Cliente Aniversariante', nif: '245678913', client_phone: '912000000',
    next_birthday: '2026-10-04', observed_date: '2026-10-04', is_weekend_or_holiday: false,
    days_until: 6, age_turning: 40, owner_name: 'Consultora Teste', owner_phone: '936111222',
    policies: [], ...over,
});

const render = (clients, showOwner) => plain(renderToStaticMarkup(React.createElement(Anniversaries, {
    auth: { user: { id: 1, name: 'Teste' } }, clients, leadDays: 7, windowDays: 15, showOwner,
})));

test('com a equipa à vista: o consultor leva o seu contacto por baixo, sem coluna própria', () => {
    const text = render([row({})], true);
    // Âncora: a tabela e o consultor foram desenhados.
    assert.ok(text.includes('Cliente Aniversariante'));
    assert.ok(text.includes('Consultora Teste'));
    assert.ok(text.includes('936111222'), 'o contacto do consultor tem de continuar visível');
    assert.ok(!text.includes('Contacto Consultor'), 'a coluna própria saiu');
    assert.ok(!text.includes('Lembrete (dia útil)'), 'a coluna do lembrete saiu');
    assert.ok(text.includes('nos próximos 15 dias'));
});

test('o selo do lembrete antecipado só aparece quando o dia útil difere do aniversário', () => {
    const shifted = render([row({ next_birthday: '2026-10-04', observed_date: '2026-10-02', is_weekend_or_holiday: true })], false);
    assert.ok(shifted.includes('lembrete 02/10/2026'), 'a data do lembrete antecipado tem de aparecer');
    // A célula da data mostra o ANIVERSÁRIO (04/10), não o lembrete: 02/10 só no selo.
    assert.ok(shifted.includes('04/10/2026'), 'a data do aniversário aparece na linha com lembrete antecipado');
    assert.strictEqual(shifted.split('02/10/2026').length - 1, 1, 'a data do lembrete só aparece no selo');
    const sameDay = render([row({})], false);
    assert.ok(sameDay.includes('04/10/2026'), 'âncora: a data do aniversário aparece');
    assert.ok(!sameDay.includes('lembrete '), 'sem antecipação não há selo');
});

test('a ver só a carteira: sem consultor nem o contacto dele', () => {
    const text = render([row({})], false);
    assert.ok(text.includes('Cliente Aniversariante'));
    assert.ok(!text.includes('936111222'));
});
