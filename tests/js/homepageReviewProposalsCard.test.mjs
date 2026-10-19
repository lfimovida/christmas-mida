// LF-100272 — o cartão «Rever Propostas» só aparece a quem a rota deixa entrar.
//
// O cartão era desenhado sem condição na «Área Administrativa», que também é a
// página inicial do Diretor de Operações e do SuperAdmin; a rota
// (ProposalsController::reviewProposals) devolve-lhes 404. A regra passou a
// viver num só sítio no servidor (App\Support\ReviewProposalsAccess) e chega ao
// ecrã como a prop partilhada `routeAccess.reviewProposals`.
//
// Este teste DESCOBRE todos os componentes da página inicial que importam o
// cartão (não os enumera: um componente novo entra sozinho) e, para cada um:
//   • com routeAccess.reviewProposals = true  → o cartão está lá (âncora);
//   • com false, ou sem a prop               → o cartão não está.
// A outra metade — a prop é true exatamente quando a rota deixa entrar — é o
// HomepageCardRouteCoherenceTest (PHP), que percorre todos os papéis.
//
// Run: `node tests/js/homepageReviewProposalsCard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, dirname, resolve, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, renderPage } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const jsRoot = resolve(here, '..', '..', 'resources/js');

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };

// usePage() lê as props que cada caso define aqui.
globalThis.__lfPageProps = {};
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const CARD_HREF = 'href="/__route__/proposal.review"';

function walk(dir) {
    return readdirSync(dir).flatMap((name) => {
        const p = join(dir, name);
        return statSync(p).isDirectory() ? walk(p) : [p];
    });
}

const users = walk(join(jsRoot, 'Components/Homepage'))
    .filter((p) => p.endsWith('.jsx') && !p.includes('/ResponsibilityCards/'))
    .filter((p) => /ResponsibilityCards\/ReviewProposals['"]/.test(readFileSync(p, 'utf8')))
    .map((p) => relative(jsRoot, p).replaceAll('\\', '/'))
    .sort();

test('há componentes da página inicial que desenham «Rever Propostas» (senão o teste é vazio)', () => {
    assert.ok(users.includes('Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities.jsx'),
        `descobertos: ${users.join(', ')}`);
});

const baseProps = { errors: {}, auth: { user: { id: 1, roles: ['CEO'], can_access_insurance: true } } };
// Todas as áreas abertas, para o cartão ser renderizado quando é para ser.
const componentProps = { isOpen: true, user: { roles: ['CEO'] }, userRole: 'CEO' };

for (const file of users) {
    const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });

    test(`${file}: com routeAccess.reviewProposals=true o cartão aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps, routeAccess: { reviewProposals: true } };
        assert.ok(renderPage(Component, componentProps).includes(CARD_HREF));
    });

    test(`${file}: com routeAccess.reviewProposals=false o cartão não aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps, routeAccess: { reviewProposals: false } };
        const html = renderPage(Component, componentProps);
        assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
        assert.ok(!html.includes(CARD_HREF));
    });

    test(`${file}: sem a prop o cartão não aparece`, () => {
        globalThis.__lfPageProps = { ...baseProps };
        assert.ok(!renderPage(Component, componentProps).includes(CARD_HREF));
    });
}
