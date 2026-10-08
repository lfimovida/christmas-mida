// LF-1472 — o Coordenador Nacional (e Coordenador, Diretor de Operações) chega a
// /comissoes pela página inicial; e a página explica o mês por publicar.
//
// Run: `node tests/js/comissoesCoordenadorNacional.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, renderPage } from './renderPage.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};
const inertiaStub = `
import { createElement } from 'react';
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const router = { visit() {} };
export const Link = ({ href, children }) => createElement('a', { href }, children);
`;

const Commercial = await loadComponent('Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx', { inertiaStub });

test('a área Comercial (Coordenador Nacional) desenha o cartão «Comissões» para /comissoes', () => {
    globalThis.__lfPageProps = { homepageNavigation: { personalCommissions: true }, routeAccess: {} };
    const html = renderPage(Commercial, { isOpen: true, user: { roles: ['NationalCoordinator'] }, userRole: 'NationalCoordinator' });
    assert.ok(html.includes('href="/__route__/comissoes"'), html);
    assert.ok(html.includes('Comissões'));
});

test('sem a audiência (homepageNavigation.personalCommissions=false) o cartão não se desenha', () => {
    globalThis.__lfPageProps = { homepageNavigation: { personalCommissions: false }, routeAccess: {} };
    const html = renderPage(Commercial, { isOpen: true, user: { roles: ['X'] }, userRole: 'X' });
    assert.ok(!html.includes('href="/__route__/comissoes"'));
});

test('a página Consultor mostra a frase do mês por publicar', () => {
    const src = readFileSync(resolve(root, 'resources/js/Pages/Comissoes/Consultor.jsx'), 'utf8');
    assert.match(src, /unpublishedNotice = null/);
    assert.match(src, /\{unpublishedNotice && \(/);
    assert.match(src, /data-testid="comissoes-unpublished-notice"/);
});
