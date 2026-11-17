// LF-100326 / LF-100361 — a página inicial de CADA papel desenha EXATAMENTE os
// cartões de tests/fixtures/homepage_role_cards.json.
//
// A outra metade — o servidor dá a esse papel o routeAccess do ficheiro e cada
// rota da lista abre-lhe com 2xx — é o HomepagePerRoleTest (PHP), que lê o
// mesmo ficheiro. Um cartão acrescentado a uma página sem entrar no ficheiro
// faz este teste parar; um que entre no ficheiro com uma rota que recusa o
// papel faz parar o PHP.
//
// O render é da PÁGINA (resources/js/Pages/Homepage/<Papel>.jsx), com o
// HomepageLayout reduzido aos filhos e todas as áreas da página abertas (o
// ResponsibilityButton real só abre a que o utilizador clicou) — senão o render
// estático só veria os cartões que estão sempre visíveis.
//
// Run: `node tests/js/homepageRoleCards.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync, readdirSync } from 'node:fs';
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

const STUBS = {
    'Layouts/HomepageLayout': resolve(here, 'stubs/HomepageLayoutStub.jsx'),
    'Components/Homepage/ResponsibilityButton': resolve(here, 'stubs/ResponsibilityButtonStub.jsx'),
};

async function render(page, role, routeAccess, props = {}) {
    const Component = await loadComponent(`Pages/${page}.jsx`, { inertiaStub: INERTIA_STUB, replaceModules: STUBS });
    const auth = { user: { id: 1, roles: [role], can_access_insurance: true } };
    globalThis.__lfPageProps = { errors: {}, auth, routeAccess, ...props };
    return drawnRoutes(renderPage(Component, { auth, userRole: role }));
}

test('o ficheiro cobre uma página inicial por papel e todas as páginas Homepage/*.jsx', () => {
    const pages = new Set(Object.values(fixture).map((spec) => spec.page));
    const onDisk = readdirSync(resolve(root, 'resources/js/Pages/Homepage'))
        .filter((f) => f.endsWith('.jsx'))
        // Default é a página de recurso de quem não tem página própria: sem cartões.
        .filter((f) => f !== 'Default.jsx')
        .map((f) => `Homepage/${f.replace(/\.jsx$/, '')}`);
    assert.deepStrictEqual([...pages].sort(), onDisk.sort(),
        'uma página inicial nova (ou apagada) tem de entrar (sair) do ficheiro');
});

for (const [role, spec] of Object.entries(fixture)) {
    test(`${role}: com o routeAccess do servidor a página ${spec.page} desenha exatamente as rotas do ficheiro`, async () => {
        const routes = await render(spec.page, role, spec.routeAccess, spec.props);
        // O 3D Designer não recebe cartão nenhum (RestrictVisualDesigner): é o
        // único que pode sair vazio — e só com o routeAccess todo a false.
        if (Object.values(spec.routeAccess).some(Boolean)) assert.ok(routes.length > 0, 'nenhum cartão desenhado');
        // Conjunto (com repetições), não ordem: reordenar cartões não obriga a
        // mexer no ficheiro; um cartão a mais, a menos ou duplicado sim.
        assert.deepStrictEqual([...routes].sort(), [...spec.routes].sort());
    });
}

const HOUSING = ['admin.houses.index', 'admin.real-estate.settings', 'admin.real-estate.analytics'];
const REM = fixture.RealEstateManager;

test('RealEstateManager: os três cartões do Imobiliário vêm de routeAccess.housingManagement', async () => {
    // Âncora: com true estão lá os três.
    const on = await render(REM.page, 'RealEstateManager', { ...REM.routeAccess, housingManagement: true }, REM.props);
    for (const r of HOUSING) assert.ok(on.includes(r), `${r} em falta com housingManagement=true`);

    const off = await render(REM.page, 'RealEstateManager', { ...REM.routeAccess, housingManagement: false }, REM.props);
    assert.ok(off.includes('simulate'), 'sem cartões nenhuns — a verificação seria vazia');
    for (const r of HOUSING) assert.ok(!off.includes(r), `${r} desenhado com housingManagement=false`);

    const missing = await render(REM.page, 'RealEstateManager', undefined, REM.props);
    for (const r of HOUSING) assert.ok(!missing.includes(r), `${r} desenhado sem a prop`);
});

test('Coordenador regional: «Rever Propostas» aparece quando a rota o deixar entrar', async () => {
    const spec = fixture.NorthCoordinator;
    const on = await render(spec.page, 'NorthCoordinator', { ...spec.routeAccess, reviewProposals: true }, spec.props);
    assert.ok(on.includes('proposal.review'));
    const off = await render(spec.page, 'NorthCoordinator', spec.routeAccess, spec.props);
    assert.ok(off.length > 0 && !off.includes('proposal.review'));
});
