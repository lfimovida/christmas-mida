// LF-1403 — um só «Rever» (seguros + crédito) na página inicial, e os
// separadores Seguros | Crédito nas duas listas.
//
// As páginas iniciais que tinham «Rever Propostas» e «Processos de Crédito»
// lado a lado passam a ter um cartão só (<ReviewProposalsCard withCredit />).
// O que se prova, para CADA componente que passa `withCredit` (descobertos,
// não enumerados):
//   • as duas rotas abertas      → um cartão «Rever» para proposal.review e
//                                  nenhum cartão para processes (era o duplicado);
//   • só seguros                 → «Rever Propostas», como antes;
//   • só crédito (contas só-crédito, Coordenadores regionais)
//                                → «Processos de Crédito», como antes;
//   • nenhuma                    → nenhum dos dois.
// E, para quem NÃO passa `withCredit` (a «Área Administrativa», a página do
// Coordenador Nacional, a Diretora Financeira): só crédito não desenha cartão
// nenhum — nenhum papel ganha uma entrada que não tinha.
// Os separadores (Components/Proposals/ReviewTabs) só aparecem com as duas
// rotas abertas, cada um a apontar para a sua rota.
//
// Run: `node tests/js/homepageReviewUnifiedCard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, dirname, resolve, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, renderPage } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const jsRoot = resolve(here, '..', '..', 'resources/js');

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const REVIEW = 'href="/__route__/proposal.review"';
const PROCESSES = 'href="/__route__/processes"';
const count = (html, needle) => html.split(needle).length - 1;

function walk(dir) {
    return readdirSync(dir).flatMap((name) => {
        const p = join(dir, name);
        return statSync(p).isDirectory() ? walk(p) : [p];
    });
}

const homepageFiles = walk(join(jsRoot, 'Components/Homepage'))
    .filter((p) => p.endsWith('.jsx') && !p.includes('/ResponsibilityCards/'));
const importsReview = (p) => /ResponsibilityCards\/ReviewProposals['"]/.test(readFileSync(p, 'utf8'));
const unified = homepageFiles
    .filter((p) => importsReview(p) && /<ReviewProposalsCard\b[^>]*\bwithCredit\b/.test(readFileSync(p, 'utf8')))
    .map((p) => relative(jsRoot, p))
    .sort();
const plain = homepageFiles
    .filter((p) => importsReview(p) && !/\bwithCredit\b/.test(readFileSync(p, 'utf8')))
    .map((p) => relative(jsRoot, p))
    .sort();

test('os componentes que tinham os dois cartões lado a lado usam o cartão único', () => {
    for (const role of ['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'AdministrativeCoordinator',
        'RegionalCoordinator', 'CreditTeamManager', 'MockConsultant']) {
        assert.ok(unified.includes(`Components/Homepage/Responsibilities/${role}Responsibilities.jsx`),
            `${role}: descobertos ${unified.join(', ')}`);
    }
    for (const file of unified) {
        assert.ok(!/ResponsibilityCards\/ProcessManagement['"]/.test(readFileSync(join(jsRoot, file), 'utf8')),
            `${file} ainda desenha «Processos de Crédito» ao lado do «Rever»`);
    }
});

test('há componentes sem withCredit (senão a metade «sem entrada nova» seria vazia)', () => {
    assert.ok(plain.includes('Components/Homepage/Responsibilities/TopLevel/AdministrationResponsibilities.jsx'),
        `descobertos: ${plain.join(', ')}`);
});

const baseProps = { errors: {}, auth: { user: { id: 1, roles: ['CEO'], can_access_insurance: true } } };
const componentProps = { isOpen: true, user: { roles: ['CEO'] }, userRole: 'CEO' };
function render(Component, routeAccess) {
    globalThis.__lfPageProps = { ...baseProps, routeAccess };
    return renderPage(Component, componentProps);
}

for (const file of unified) {
    const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });

    test(`${file}: seguros e crédito → um só «Rever», sem «Processos de Crédito» ao lado`, () => {
        const html = render(Component, { reviewProposals: true, processes: true });
        assert.strictEqual(count(html, REVIEW), 1);
        assert.strictEqual(count(html, PROCESSES), 0);
        assert.ok(html.includes('>Rever</span>'));
        assert.ok(!html.includes('Rever Propostas'));
    });

    test(`${file}: só seguros → «Rever Propostas», como antes`, () => {
        const html = render(Component, { reviewProposals: true, processes: false });
        assert.strictEqual(count(html, REVIEW), 1);
        assert.ok(html.includes('Rever Propostas'));
        assert.strictEqual(count(html, PROCESSES), 0);
    });

    test(`${file}: só crédito → «Processos de Crédito», como antes`, () => {
        const html = render(Component, { reviewProposals: false, processes: true });
        assert.strictEqual(count(html, PROCESSES), 1);
        assert.ok(html.includes('Processos de Crédito'));
        assert.strictEqual(count(html, REVIEW), 0);
    });

    test(`${file}: nenhuma das rotas → nenhum dos cartões`, () => {
        const html = render(Component, { reviewProposals: false, processes: false });
        assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
        assert.strictEqual(count(html, REVIEW), 0);
        assert.strictEqual(count(html, PROCESSES), 0);
    });
}

for (const file of plain) {
    const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });

    // O próprio ficheiro pode desenhar «Processos de Crédito» (não é o caso de
    // nenhum hoje); o cartão de revisão é que não pode juntar outro.
    const ownProcessesCards = /ResponsibilityCards\/ProcessManagement['"]/.test(readFileSync(join(jsRoot, file), 'utf8')) ? 1 : 0;

    test(`${file}: sem withCredit, só crédito não ganha cartão de revisão`, () => {
        const html = render(Component, { reviewProposals: false, processes: true });
        assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
        assert.strictEqual(count(html, REVIEW), 0);
        assert.strictEqual(count(html, PROCESSES), ownProcessesCards);
        assert.ok(!html.includes('>Rever</span>'));
    });
}

const Tabs = await loadComponent('Components/Proposals/ReviewTabs.jsx', { inertiaStub: INERTIA_STUB });

test('ReviewTabs: com as duas rotas, Seguros → proposal.review e Crédito → processes', () => {
    const html = render(Tabs, { reviewProposals: true, processes: true });
    assert.match(html, /<a href="\/__route__\/proposal\.review"[^>]*>Seguros<\/a>|<a href="\/__route__\/proposal\.review">Seguros<\/a>/);
    assert.match(html, /<a href="\/__route__\/processes"[^>]*>Crédito<\/a>|<a href="\/__route__\/processes">Crédito<\/a>/);
});

for (const access of [{ reviewProposals: true, processes: false }, { reviewProposals: false, processes: true }, {}]) {
    test(`ReviewTabs: sem as duas rotas não desenha nada (${JSON.stringify(access)})`, () => {
        assert.strictEqual(render(Tabs, access), '');
    });
}

// Revisão do #821 (LOW) — o separador «Crédito» não pode deitar fora o
// estreitamento LF-1374 do URL atual (creditRoute), e não leva os filtros da
// revisão de seguros, que não são chaves do quadro de crédito.
test('ReviewTabs: «Crédito» leva o estreitamento LF-1374 do URL atual e nada mais', () => {
    const realRoute = globalThis.route;
    const realLocation = globalThis.window.location;
    globalThis.route = (name, params = {}) => {
        const qs = new URLSearchParams(params).toString();
        return `/__route__/${name}${qs ? `?${qs}` : ''}`;
    };
    try {
        globalThis.window.location = {
            origin: 'http://localhost',
            search: '?consultant_ids=4,7&scope=team&network_role=TeamDirector&user_id=9&status_id=2&search=abc',
        };
        const html = render(Tabs, { reviewProposals: true, processes: true });
        const credit = html.match(/<a href="([^"]*)"[^>]*>Crédito<\/a>/);
        assert.ok(credit, html);
        const url = new URL(credit[1].replaceAll('&amp;', '&'), 'http://x');
        assert.strictEqual(url.pathname, '/__route__/processes');
        assert.deepStrictEqual(Object.fromEntries(url.searchParams),
            { consultant_ids: '4,7', scope: 'team', network_role: 'TeamDirector' });
        // O separador «Seguros» abre a revisão como o cartão abria.
        assert.match(html, /<a href="\/__route__\/proposal\.review"[^>]*>Seguros<\/a>/);

        // Sem estreitamento no URL: o mesmo destino do antigo cartão.
        globalThis.window.location = { origin: 'http://localhost', search: '' };
        assert.match(render(Tabs, { reviewProposals: true, processes: true }),
            /<a href="\/__route__\/processes"[^>]*>Crédito<\/a>/);
    } finally {
        globalThis.route = realRoute;
        globalThis.window.location = realLocation;
    }
});
