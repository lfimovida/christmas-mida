// LF-100338 — cada cartão da página inicial guardado por `routeAccess` só
// aparece quando a entrada dele é true.
//
// É a metade do ecrã do HomepageCardRouteCoherenceTest (PHP): lá prova-se que
// cada entrada de `routeAccess` é true exatamente quando a rota deixa entrar;
// aqui prova-se que o cartão obedece à entrada. As duas juntas dão «o cartão só
// aparece a quem a rota deixa entrar».
//
// Os componentes que desenham cada cartão são DESCOBERTOS (não enumerados): um
// componente novo que importe o cartão entra sozinho no teste. Para cada um:
//   • com todas as entradas a true   → o cartão está lá (âncora);
//   • com a SUA entrada a false      → o cartão desaparece, e outro cartão
//                                      continua desenhado (senão seria vazio);
//   • sem a prop `routeAccess`       → o cartão não está.
// O «Rever Propostas» tem o seu próprio teste (homepageReviewProposalsCard).
//
// Run: `node tests/js/homepageRouteAccessCards.test.mjs`.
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

// Entrada de `routeAccess` → a rota do cartão e como se descobre quem o desenha.
// `card`: o componente em ResponsibilityCards que se guarda sozinho.
// `accessKey`: o DashboardCard é genérico — quem o usa passa accessKey="…".
const CARDS = {
    processes: { route: 'processes', card: 'ProcessManagement' },
    commissionsFinancial: { route: 'commissions.financial', card: 'Commissions' },
    dashboardTeam: { route: 'dashboard.team', accessKey: true },
    houses: { route: 'admin.houses.index', card: 'Houses' },
    realEstateSettings: { route: 'admin.real-estate.settings', card: 'RealEstateSettings' },
    realEstateAnalytics: { route: 'admin.real-estate.analytics', card: 'RealEstateAnalytics' },
    pdeadsEligible: { route: 'pdeads.eligible', card: 'PdeadsEligible' },
    financialEscriturados: { route: 'financial.escriturados', accessKey: true },
    generateCommissions: { route: 'commissions.generate', card: 'GenerateCommissions' },
    rvsSync: { route: 'rvs.sync', card: 'SincronizacaoRVS' },
};

const ALL_TRUE = Object.fromEntries([...Object.keys(CARDS), 'reviewProposals'].map((k) => [k, true]));

function walk(dir) {
    return readdirSync(dir).flatMap((name) => {
        const p = join(dir, name);
        return statSync(p).isDirectory() ? walk(p) : [p];
    });
}

const homepageFiles = walk(join(jsRoot, 'Components/Homepage'))
    .filter((p) => p.endsWith('.jsx') && !p.includes('/ResponsibilityCards/'));

function usersOf(key) {
    const spec = CARDS[key];
    const needle = spec.accessKey
        ? new RegExp(`accessKey="${key}"`)
        : new RegExp(`ResponsibilityCards/${spec.card}['"]`);
    return homepageFiles
        .filter((p) => needle.test(readFileSync(p, 'utf8')))
        .map((p) => relative(jsRoot, p))
        .sort();
}

const baseProps = { errors: {}, auth: { user: { id: 1, roles: ['CEO'], can_access_insurance: true } }, canRegisterStaff: true };
const componentProps = { isOpen: true, user: { roles: ['CEO'] }, userRole: 'CEO' };

const componentCache = new Map();
async function component(file) {
    if (!componentCache.has(file)) {
        componentCache.set(file, await loadComponent(file, { inertiaStub: INERTIA_STUB }));
    }
    return componentCache.get(file);
}

function render(Component, routeAccess) {
    globalThis.__lfPageProps = routeAccess === undefined ? { ...baseProps } : { ...baseProps, routeAccess };
    return renderPage(Component, componentProps);
}

for (const [key, spec] of Object.entries(CARDS)) {
    const href = `href="/__route__/${spec.route}"`;
    const users = usersOf(key);

    test(`${key}: há componentes da página inicial que desenham o cartão (senão o teste é vazio)`, () => {
        assert.ok(users.length > 0, `nenhum componente desenha o cartão de ${spec.route}`);
    });

    for (const file of users) {
        const Component = await component(file);

        test(`${file} · ${key}: com a entrada a true o cartão aparece`, () => {
            assert.ok(render(Component, ALL_TRUE).includes(href));
        });

        test(`${file} · ${key}: com a entrada a false o cartão não aparece`, () => {
            const html = render(Component, { ...ALL_TRUE, [key]: false });
            assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
            assert.ok(!html.includes(href));
        });

        test(`${file} · ${key}: sem a prop o cartão não aparece`, () => {
            assert.ok(!render(Component).includes(href));
        });
    }
}

// A área «Gestão Imobiliário» só tem os três cartões do imobiliário: sem
// nenhum, o botão da área desaparece (senão abria vazio ao Coordenador/CN).
test('ResponsibilitiesContainer: a área «Gestão Imobiliário» só aparece com pelo menos um cartão do imobiliário', async () => {
    const Container = await component('Components/Homepage/ResponsibilitiesContainer.jsx');
    const noRealEstate = { ...ALL_TRUE, houses: false, realEstateSettings: false, realEstateAnalytics: false };

    assert.ok(render(Container, ALL_TRUE).includes('Gestão Imobiliário'));
    assert.ok(render(Container, { ...noRealEstate, realEstateAnalytics: true }).includes('Gestão Imobiliário'));

    const html = render(Container, noRealEstate);
    assert.ok(html.includes('Área Comercial'), 'o contentor não renderizou as outras áreas');
    assert.ok(!html.includes('Gestão Imobiliário'));
});
