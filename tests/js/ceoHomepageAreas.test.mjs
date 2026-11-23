// LF-100241 — the CEO sees every area of the platform.
//
// Pages the server already opened to the CEO had no card on any of the CEO's
// homepage areas — they only existed on other profiles' homepages: «Perguntas
// dos Formandos» (Academy), «Gestão dos Bancos Mutuantes», «Emitir
// Financiamento», «Equipa» (credit) and «Leads» (marketing).
//
// The same area components also render for SuperAdmin and the Operations
// Director, who are not let into all of those pages — so the cards must show
// for the CEO role only.
//
// Asserts the REAL HTML of the area components the CEO homepage renders.
//
// Run: `node tests/js/ceoHomepageAreas.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// Cards are Inertia <Link>s: the stub renders a plain anchor so the target
// route shows up in the HTML.
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps ?? {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;

globalThis.route = (name) => '/__route__/' + name;

const areasDir = join(root, 'resources/js/Components/Homepage/Responsibilities/TopLevel');
const dir = bundleDir('ceo-areas-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const entry = join(dir, 'entry.jsx');
writeFileSync(entry, `
export { default as Academic } from ${JSON.stringify(join(areasDir, 'AcademicResponsibilities.jsx'))};
export { default as Credit } from ${JSON.stringify(join(areasDir, 'CreditManagementResponsibilities.jsx'))};
export { default as Marketing } from ${JSON.stringify(join(areasDir, 'MarketingResponsibilities.jsx'))};
`);
const out = join(dir, 'areas.mjs');

await build({
    entryPoints: [entry],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: {
        '@': join(root, 'resources/js'),
        '@inertiajs/react': stub,
    },
    // Some icon packages ship CommonJS that require('react'); give the ESM
    // bundle a require() so they share the external React.
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const areas = await import(pathToFileURL(out).href);

const render = (Area, roles, userRole) =>
    renderToStaticMarkup(React.createElement(Area, { isOpen: true, user: { roles }, userRole }));

// The CEO-only cards, per area, by the route each one opens.
const CEO_CARDS = {
    Academic: ['academy.trainer.questions'],
    Credit: ['bancos-mutuantes.index', 'proposal.start-funding', 'staff'],
    Marketing: ['dashboard.leads'],
};

let failures = 0;
const check = (label, fn) => {
    try {
        fn();
        console.log(`  ok  ${label}`);
    } catch (e) {
        failures++;
        console.log(`  FAIL ${label}\n       ${e.message}`);
    }
};

// LF-1931 — o cartão «Leads» segue routeAccess.dashboardLeads; o servidor dá-o
// a true a estes três papéis (HomepageCardRouteCoherenceTest, PHP), e o que
// esconde o cartão ao SuperAdmin e ao Diretor de Operações continua a ser o isCEO.
globalThis.__lfPageProps = { routeAccess: { dashboardLeads: true } };
for (const [area, routes] of Object.entries(CEO_CARDS)) {
    // Roles arrive both as strings (Inertia share) and as { name } objects.
    for (const roles of [['CEO'], [{ name: 'CEO' }]]) {
        const html = render(areas[area], roles, 'CEO');
        for (const r of routes) {
            check(`${area}: CEO (${typeof roles[0]}) has the card for ${r}`, () =>
                assert.ok(html.includes(`/__route__/${r}"`), `no link to ${r} in:\n${html}`));
        }
    }

    // SuperAdmin gets the CEO page (userRole "CEO"); the Operations Director
    // renders the same areas. Neither gets these cards.
    for (const [roles, userRole] of [[['SuperAdmin'], 'CEO'], [['OperationsDirector'], 'OperationsDirector']]) {
        const html = render(areas[area], roles, userRole);
        for (const r of routes) {
            check(`${area}: ${roles[0]} does not get the card for ${r}`, () =>
                assert.ok(!html.includes(`/__route__/${r}"`), `unexpected link to ${r}`));
        }
    }
}

globalThis.__lfPageProps = undefined;

// The cards that were already there stay there for the CEO.
// LF-100246 — the credit simulator is reached through «Simular» (Área
// Comercial), no longer through its own card in this area.
// LF-100338 — «Processos de Crédito» segue routeAccess.processes; o CEO
// recebe-o a true (provado em HomepageCardRouteCoherenceTest, PHP).
check('Credit: CEO keeps the credit dashboard and processes, without a separate simulator card', () => {
    globalThis.__lfPageProps = { routeAccess: { processes: true } };
    const html = render(areas.Credit, ['CEO'], 'CEO');
    globalThis.__lfPageProps = undefined;
    assert.ok(html.includes('/__route__/dashboard.credit"'), 'no link to dashboard.credit');
    assert.ok(html.includes('Processos de Crédito'));
    assert.ok(!html.includes('Simulador de Crédito'));
});
check('Academic: CEO keeps the Academy management cards', () => {
    const html = render(areas.Academic, ['CEO'], 'CEO');
    for (const r of ['academy.dashboard', 'academy.candidates.index', 'academy.modules.index']) {
        assert.ok(html.includes(`/__route__/${r}"`), `no link to ${r}`);
    }
});

if (failures) {
    console.log(`\n${failures} failing`);
    process.exit(1);
}
console.log('\nall passing');
