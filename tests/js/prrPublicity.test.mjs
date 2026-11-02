// LF-1572 — publicitação do PRR: a barra de logótipos no rodapé público (que
// todas as páginas públicas usam) liga à página «Projetos cofinanciados», e a
// página mostra a ficha, o texto e o cartaz para descarregar.
//
// Correr: `node tests/js/prrPublicity.test.mjs`.
import assert from 'node:assert';
import { existsSync, statSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, loadPage, renderPage } from './renderPage.mjs';
import { PRR_LOGOS, PRR_POSTER } from '../../resources/js/lib/prrPublicity.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
let passed = 0;
async function test(name, fn) { await fn(); passed++; console.log('  ok -', name); }

// O Link do renderPage só devolve os filhos; aqui o href é o que se testa.
const STUB = `
import React from 'react';
export const usePage = () => ({ props: { errors: {}, auth: { user: null } } });
export const Link = ({ href, children, ...rest }) => React.createElement('a', { href, ...rest }, children);
export const Head = () => null;
export const router = { on() { return () => {}; } };
`;

await test('the logo files and the poster exist under public/', () => {
    for (const path of [PRR_LOGOS.color, PRR_LOGOS.white, PRR_POSTER]) {
        const file = join(root, 'public', path);
        assert.ok(existsSync(file), `${path} is missing`);
        assert.ok(statSync(file).size > 1000, `${path} is empty`);
    }
});

for (const variant of ['default', 'credit', 'real-estate']) {
    await test(`the public footer (${variant}) shows the white logo bar linking to the page`, async () => {
        const Footer = await loadComponent('Components/Guest/GuestFooter.jsx', { inertiaStub: STUB.replace('auth: { user: null }', 'auth: { user: null }, realEstateMediator: { email: "x@y.pt", phone: "1", phoneE164: "1", whatsapp: "1", disclosure: "d" }') });
        const html = renderPage(Footer, { variant });
        assert.match(html, /<a href="\/__route__\/cofinanced-projects"[^>]*data-testid="prr-footer-link"/);
        assert.match(html, /<img src="\/img\/prr\/barra-logos-branco\.png"[^>]*alt="Plano de Recuperação e Resiliência/);
        // Altura fixada, largura automática: a barra nunca é distorcida.
        assert.match(html, /class="h-16 sm:h-20 w-auto max-w-full object-contain"/);
    });
}

await test('the page shows the sheet, the three paragraphs and the poster download', async () => {
    const Page = await loadPage('ProjetosCofinanciados.jsx', { inertiaStub: STUB });
    const html = renderPage(Page, {
        sheet: [{ label: 'Entidade beneficiária', value: 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL, LDA' }],
        objectives: ['Parágrafo um.', 'Parágrafo dois.', 'Parágrafo três.'],
    });
    assert.match(html, /<h1[^>]*>Projetos cofinanciados<\/h1>/);
    assert.match(html, /<img src="\/img\/prr\/barra-logos-cor\.png"/);
    assert.match(html, /<th scope="row"[^>]*>Entidade beneficiária<\/th><td[^>]*>GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL, LDA<\/td>/);
    assert.match(html, /Objetivos, atividades e resultados esperados/);
    assert.strictEqual((html.match(/Parágrafo (um|dois|três)\./g) || []).length, 3);
    assert.match(html, /<a href="\/img\/prr\/cartaz-prr-fmb-connect-ai\.pdf" download=""/);
});

console.log(`prrPublicity: ${passed} passed`);
