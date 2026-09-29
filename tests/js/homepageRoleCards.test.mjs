// LF-100326 — os papéis que não tinham página inicial (Gestor(a) de
// Imobiliário, Coordenador(a) Norte e Sul) desenham EXATAMENTE os cartões de
// tests/fixtures/homepage_role_cards.json.
//
// A outra metade — o servidor dá a esse papel o routeAccess do ficheiro e cada
// rota da lista abre-lhe com 2xx — é o HomepagePerRoleTest (PHP), que lê o
// mesmo ficheiro. Um cartão acrescentado ao componente sem entrar no ficheiro
// faz este teste parar; um que entre no ficheiro com uma rota que recusa o
// papel faz parar o PHP.
//
// Run: `node tests/js/homepageRoleCards.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadComponent, renderPage } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const fixture = JSON.parse(readFileSync(resolve(root, 'tests/fixtures/homepage_role_cards.json'), 'utf8')).roles;

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

/** Rotas dos cartões desenhados, pela ordem em que aparecem. */
function drawnRoutes(html) {
    return [...html.matchAll(/href="\/__route__\/([^"]+)"/g)].map((m) => m[1]);
}

async function render(file, role, routeAccess) {
    const Component = await loadComponent(file, { inertiaStub: INERTIA_STUB });
    globalThis.__lfPageProps = {
        errors: {},
        auth: { user: { id: 1, roles: [role], can_access_insurance: true } },
        routeAccess,
    };
    return drawnRoutes(renderPage(Component, { user: { roles: [role] }, userRole: role }));
}

test('o ficheiro cobre os três papéis que ganharam página', () => {
    assert.deepStrictEqual(Object.keys(fixture).sort(), ['NorthCoordinator', 'RealEstateManager', 'SouthCoordinator']);
});

for (const [role, spec] of Object.entries(fixture)) {
    test(`${role}: a página ${spec.page} usa ${spec.cards}`, () => {
        const pageSrc = readFileSync(resolve(root, 'resources/js/Pages', `${spec.page}.jsx`), 'utf8');
        const component = spec.cards.replace(/^Components\//, '').replace(/\.jsx$/, '');
        // A página do Sul reutiliza a do Norte: segue esse import.
        const viaNorth = /from "\.\/NorthCoordinator"/.test(pageSrc)
            ? readFileSync(resolve(root, 'resources/js/Pages/Homepage/NorthCoordinator.jsx'), 'utf8')
            : '';
        assert.ok(
            pageSrc.includes(`@/Components/${component}"`) || viaNorth.includes(`@/Components/${component}"`),
            `${spec.page}.jsx não importa ${spec.cards}`,
        );
    });

    test(`${role}: com o routeAccess do servidor desenha exatamente as rotas do ficheiro`, async () => {
        const routes = await render(spec.cards, role, spec.routeAccess);
        assert.ok(routes.length > 0, 'nenhum cartão desenhado');
        // Conjunto (com repetições), não ordem: reordenar cartões não obriga a
        // mexer no ficheiro; um cartão a mais, a menos ou duplicado sim.
        assert.deepStrictEqual([...routes].sort(), [...spec.routes].sort());
    });
}

const HOUSING = ['admin.houses.index', 'admin.real-estate.settings', 'admin.real-estate.analytics'];
const REM = fixture.RealEstateManager;

test('RealEstateManager: os três cartões do Imobiliário vêm de routeAccess.housingManagement', async () => {
    // Âncora: com true estão lá os três.
    const on = await render(REM.cards, 'RealEstateManager', { ...REM.routeAccess, housingManagement: true });
    for (const r of HOUSING) assert.ok(on.includes(r), `${r} em falta com housingManagement=true`);

    const off = await render(REM.cards, 'RealEstateManager', { ...REM.routeAccess, housingManagement: false });
    assert.ok(off.includes('simulate'), 'sem cartões nenhuns — a verificação seria vazia');
    for (const r of HOUSING) assert.ok(!off.includes(r), `${r} desenhado com housingManagement=false`);

    const missing = await render(REM.cards, 'RealEstateManager', undefined);
    for (const r of HOUSING) assert.ok(!missing.includes(r), `${r} desenhado sem a prop`);
});

test('Coordenador regional: «Rever Propostas» aparece quando a rota o deixar entrar', async () => {
    const spec = fixture.NorthCoordinator;
    const on = await render(spec.cards, 'NorthCoordinator', { ...spec.routeAccess, reviewProposals: true });
    assert.ok(on.includes('proposal.review'));
    const off = await render(spec.cards, 'NorthCoordinator', spec.routeAccess);
    assert.ok(off.length > 0 && !off.includes('proposal.review'));
});
