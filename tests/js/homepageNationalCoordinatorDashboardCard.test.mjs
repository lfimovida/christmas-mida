// LF-1504 — o Coordenador Nacional lê a rede inteira em /painel, mas nenhum
// cartão da página inicial o abria («Dashboard Comercial» apontava para
// /painel/equipa, que o papel não abre, e por isso desaparecia).
//
// Asserts the REAL HTML of «Área Comercial»:
//   • NC: um cartão para `dashboard` (/painel) e nenhum para `dashboard.team`;
//   • CEO: continua com o cartão de `dashboard.team` (sem regressão).
//
// Run: `node tests/js/homepageNationalCoordinatorDashboardCard.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { loadComponent, renderPage } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = {};
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const FILE = 'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx';

async function render(role, routeAccess) {
    const Component = await loadComponent(FILE, { inertiaStub: INERTIA_STUB });
    globalThis.__lfPageProps = {
        errors: {},
        auth: { user: { id: 1, roles: [role], can_access_insurance: true } },
        routeAccess,
        deniedDashboardPanels: [],
    };
    return renderPage(Component, { isOpen: true, user: { roles: [role] }, userRole: role });
}

test('NationalCoordinator: «Dashboard Comercial» abre /painel (dashboard)', async () => {
    const html = await render('NationalCoordinator', { dashboardTeam: false });
    assert.ok(html.includes('href="/__route__/dashboard"'), 'falta o cartão para /painel');
    assert.ok(!html.includes('href="/__route__/dashboard.team"'));
});

test('CEO: continua com o cartão de /painel/equipa', async () => {
    const html = await render('CEO', { dashboardTeam: true });
    assert.ok(html.includes('href="/__route__/dashboard.team"'));
    assert.ok(!html.includes('href="/__route__/dashboard"'));
});

test('Consultor sem separador Equipa: sem cartão de equipa (regra do LF-100338 intacta)', async () => {
    const html = await render('Consultant', { dashboardTeam: false });
    assert.ok(!html.includes('href="/__route__/dashboard.team"'));
});
