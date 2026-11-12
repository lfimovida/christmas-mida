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
    // LF-1166 — Processos de Imobiliário.
    realEstateProcesses: { route: 'real-estate.processes', card: 'RealEstateProcesses' },
    commissionsFinancial: { route: 'commissions.financial', card: 'Commissions' },
    dashboardTeam: { route: 'dashboard.team', accessKey: true },
    // LF-100326 — uma entrada para os três cartões do Imobiliário.
    housingManagement: { route: 'admin.houses.index', card: 'Houses' },
    'housingManagement#settings': { key: 'housingManagement', route: 'admin.real-estate.settings', card: 'RealEstateSettings' },
    'housingManagement#analytics': { key: 'housingManagement', route: 'admin.real-estate.analytics', card: 'RealEstateAnalytics' },
    pdeadsEligible: { route: 'pdeads.eligible', card: 'PdeadsEligible' },
    financialEscriturados: { route: 'financial.escriturados', accessKey: true },
    generateCommissions: { route: 'commissions.generate', card: 'GenerateCommissions' },
    rvsSync: { route: 'rvs.sync', card: 'SincronizacaoRVS' },
    // LF-100197 — Pagamentos Internos / Consultores.
    paymentsInternal: { route: 'payments.internal', card: 'InternalPayments' },
    paymentsConsultant: { route: 'payments.consultant', card: 'ConsultantPayments' },
    // LF-1653 — «Contratos» da Financeira → Consulta de Contratos.
    consultantContracts: { route: 'consultant-contracts.index', card: 'ConsultantContracts' },
    // LF-100195 — o cartão «Organograma» (OrganogramaAccess).
    organograma: { route: 'organograma.index', card: 'OrganizationalChart' },
};

const keyOf = (name) => CARDS[name].key ?? name;
const ALL_TRUE = Object.fromEntries([...Object.keys(CARDS).map(keyOf), 'reviewProposals'].map((k) => [k, true]));

function walk(dir) {
    return readdirSync(dir).flatMap((name) => {
        const p = join(dir, name);
        return statSync(p).isDirectory() ? walk(p) : [p];
    });
}

const homepageFiles = walk(join(jsRoot, 'Components/Homepage'))
    .filter((p) => p.endsWith('.jsx') && !p.includes('/ResponsibilityCards/'));

function usersOf(name) {
    const spec = CARDS[name];
    const needle = spec.accessKey
        ? new RegExp(`accessKey="${keyOf(name)}"`)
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

for (const [name, spec] of Object.entries(CARDS)) {
    const key = keyOf(name);
    const href = `href="/__route__/${spec.route}"`;
    const users = usersOf(name);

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
            // Âncora de «não é vazio»: se o componente tem cartões de outras
            // rotas, esses continuam lá. (A área do Imobiliário só tem os três
            // cartões de housingManagement: aí o vazio É o resultado certo, e a
            // âncora é o caso com a entrada a true.)
            const sameKeyRoutes = Object.entries(CARDS).filter(([n]) => keyOf(n) === key).map(([, c]) => c.route);
            const hrefs = [...render(Component, ALL_TRUE).matchAll(/href="\/__route__\/([^"?]+)/g)].map((m) => m[1]);
            if (hrefs.some((r) => !sameKeyRoutes.includes(r))) {
                assert.ok(html.includes('href="/__route__/'), 'não renderizou cartão nenhum — a verificação seria vazia');
            }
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
    // LF-1166 — the area also holds «Processos de Imobiliário».
    const noRealEstate = { ...ALL_TRUE, housingManagement: false, realEstateProcesses: false };

    assert.ok(render(Container, ALL_TRUE).includes('Gestão Imobiliário'));

    const html = render(Container, noRealEstate);
    assert.ok(html.includes('Área Comercial'), 'o contentor não renderizou as outras áreas');
    assert.ok(!html.includes('Gestão Imobiliário'));
});
