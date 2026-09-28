// LF-100250 — the Lead Centre was only reachable through the dashboard Leads tab.
// Each commercial homepage (and the «Área Comercial» of CEO / Operations Director /
// Coordinator) must show a «Centro de Leads» card pointing to /leads, right after
// «Ver Simulações» (or «Simular» where the profile has no «Ver Simulações»).
//
// Run: `node tests/js/homepageLeadCenterCard.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage } from './renderPage.mjs';

// Some cards read browser globals (DashboardCard: window.Laravel; ResponsibilityCard:
// window.location for external URLs). A bare stand-in is enough to render.
globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };

let passed = 0;
let failed = 0;
// Every profile is checked even after a failure, so a run shows the whole picture.
function test(name, fn) {
    try {
        fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n')[0]);
    }
}

// Link renders a real anchor so the card's target and order are visible in HTML.
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {} };
export const usePage = () => ({ props: { errors: {}, auth: { user: { id: 1, roles: [] } } } });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const load = (path) => loadPage(`../Components/Homepage/Responsibilities/${path}`, { inertiaStub: INERTIA_STUB });

/** Card titles in render order, with the href each one opens. */
function cards(html) {
    return [...html.matchAll(/<a href="([^"]*)">[\s\S]*?<span[^>]*>([\s\S]*?)<\/span>/g)]
        .map(([, href, title]) => ({ href, title: title.replace(/<br\/?>/g, ' ').trim() }));
}

function assertLeadCenterAfter(html, previous) {
    const list = cards(html);
    const titles = list.map((c) => c.title);
    const i = titles.indexOf('Centro de Leads');
    assert.notStrictEqual(i, -1, `no «Centro de Leads» card in: ${titles.join(', ')}`);
    assert.strictEqual(list[i].href, '/__route__/leads.index');
    assert.strictEqual(titles[i - 1], previous, `expected after «${previous}», got: ${titles.join(', ')}`);
    assert.strictEqual(titles.filter((t) => t === 'Centro de Leads').length, 1);
}

// Every profile Mida opens /leads for (MidaNavigation::LEAD_CENTRE_ROLES) must be
// enumerated here: this is the only test that renders the card for real. Review of
// #347 found NationalCoordinator missing, which is why hiding the card behind
// `userRole !== 'NationalCoordinator' && …` left the whole suite green.
// MidaLeadCentreAudienceTest asserts that every role in that constant appears here.
const profiles = [
    ['Consultant', 'ConsultantResponsibilities.jsx', {}, 'Ver Simulações'],
    ['TeamDirector', 'TeamDirectorResponsibilities.jsx', { user: { roles: [] } }, 'Simular'],
    ['JuniorDistrictDirector', 'JuniorDistrictDirectorResponsibilities.jsx', { user: { roles: [] } }, 'Simular'],
    ['Área Comercial (CEO)', 'TopLevel/CommercialResponsibilities.jsx', { isOpen: true, user: { roles: [] }, userRole: 'CEO' }, 'Ver Simulações'],
    ['Área Comercial (OperationsDirector)', 'TopLevel/CommercialResponsibilities.jsx', { isOpen: true, user: { roles: [] }, userRole: 'OperationsDirector' }, 'Ver Simulações'],
    ['Área Comercial (Coordinator)', 'TopLevel/CommercialResponsibilities.jsx', { isOpen: true, user: { roles: [] }, userRole: 'Coordinator' }, 'Ver Simulações'],
    // Pages/Homepage/NationalCoordinator.jsx renders the Coordinator homepage,
    // passing its own userRole through — so the card is decided right here.
    ['Área Comercial (NationalCoordinator)', 'TopLevel/CommercialResponsibilities.jsx', { isOpen: true, user: { roles: [] }, userRole: 'NationalCoordinator' }, 'Ver Simulações'],
];

const loaded = {};
for (const [, file] of profiles) loaded[file] ??= await load(file);

for (const [label, file, props, previous] of profiles) {
    test(`${label}: «Centro de Leads» → /leads, after «${previous}»`, () => {
        assertLeadCenterAfter(renderPage(loaded[file], props), previous);
    });
}

// Decision 17/09/2026: credit, marketing and academy profiles are unchanged.
for (const file of ['CreditManagerResponsibilities.jsx', 'MarketingDirectorResponsibilities.jsx', 'TraineeResponsibilities.jsx']) {
    const Component = await load(file);
    test(`${file}: no «Centro de Leads» card`, () => {
        const titles = cards(renderPage(Component, { user: { roles: [] } })).map((c) => c.title);
        assert.ok(titles.length > 0, 'rendered no cards at all — the check would be vacuous');
        assert.ok(!titles.includes('Centro de Leads'));
    });
}

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
