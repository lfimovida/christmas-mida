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

const read = (rel) => readFileSync(resolve(root, 'resources/js', rel), 'utf8');

test('as páginas do Coordenador (e Nacional, que a reutiliza) e do Diretor de Operações desenham o cartão «Comissões»', () => {
    for (const page of ['Pages/Homepage/Coordinator.jsx', 'Pages/Homepage/OperationsDirector.jsx']) {
        const src = read(page);
        assert.match(src, /import CreditCard from "@\/Components\/Homepage\/ResponsibilityCards\/Credit"/, page);
        assert.match(src, /<CreditCard invertColors \/>/, page);
    }
    assert.match(read('Pages/Homepage/NationalCoordinator.jsx'), /CoordinatorHomepage/);
});

test('o CEO, o SuperAdmin e a Direção Financeira ficam como em produção: nenhum novo cartão pessoal', () => {
    for (const file of [
        'Pages/Homepage/CEO.jsx',
        'Pages/Homepage/FinancialDirector.jsx',
        'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx',
        'Components/Homepage/Responsibilities/TopLevel/FinancialResponsibilities.jsx',
    ]) {
        assert.ok(!/ResponsibilityCards\/Credit"/.test(read(file)), file);
    }
});

test('o cartão segue a audiência partilhada (homepageNavigation.personalCommissions)', async () => {
    const Card = await loadComponent('Components/Homepage/ResponsibilityCards/Credit.jsx', { inertiaStub });
    globalThis.__lfPageProps = { homepageNavigation: { personalCommissions: true } };
    assert.ok(renderPage(Card).includes('href="/__route__/comissoes"'));
    globalThis.__lfPageProps = { homepageNavigation: { personalCommissions: false } };
    assert.ok(!renderPage(Card).includes('href="/__route__/comissoes"'));
});

test('a página Consultor mostra a frase do mês por publicar', () => {
    const src = readFileSync(resolve(root, 'resources/js/Pages/Comissoes/Consultor.jsx'), 'utf8');
    assert.match(src, /unpublishedNotice = null/);
    assert.match(src, /\{unpublishedNotice && \(/);
    assert.match(src, /data-testid="comissoes-unpublished-notice"/);
});
