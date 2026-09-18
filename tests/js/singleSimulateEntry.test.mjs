// LF-100246 — one simulation entry: the credit simulator and the insurance
// simulators are reached from the same «Simular» button.
//
// The credit simulator had its own homepage card («Simulador de Crédito») on
// every profile, apart from «Simular» — and «Simular» itself redirected to the
// external Real Vida agent portal, so it never reached the credit simulator.
//
// Asserts the REAL HTML of:
//  - every homepage card list (flat «Navega aqui» profiles and the CEO-style
//    areas): no «Simulador de Crédito» card, and «Simular» opens the
//    Simuladores page — exactly once where a profile had either card;
//  - the Simuladores page: credit section always, insurance section only for
//    users who can reach insurance, and the Real Vida portal as a fallback link.
//
// Run: `node tests/js/singleSimulateEntry.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync, readdirSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// usePage() reads the props the test sets on globalThis; <Link> renders a plain
// anchor so the target route shows up in the HTML.
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__pageProps ?? {} });
export const Link = ({ href, children, className }) => React.createElement('a', { href, className }, children);
export const Head = () => null;
`;
// The authenticated layout needs the whole app shell; only its children matter here.
const LAYOUT_STUB = `
import React from 'react';
export default function AuthenticatedLayout({ children }) { return React.createElement('main', null, children); }
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = globalThis.window ?? { location: { origin: 'http://localhost' } };

const respDir = join(root, 'resources/js/Components/Homepage/Responsibilities');
const flat = readdirSync(respDir).filter((f) => f.endsWith('Responsibilities.jsx'));
const topLevel = readdirSync(join(respDir, 'TopLevel')).filter((f) => f.endsWith('.jsx'));

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'simulate-entry-'));
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const layoutStub = join(dir, 'layout-stub.jsx');
writeFileSync(layoutStub, LAYOUT_STUB);
const entry = join(dir, 'entry.jsx');
const exportName = (f, prefix) => prefix + f.replace(/\.jsx$/, '');
writeFileSync(entry, [
    ...flat.map((f) => `export { default as ${exportName(f, 'Flat_')} } from ${JSON.stringify(join(respDir, f))};`),
    ...topLevel.map((f) => `export { default as ${exportName(f, 'Top_')} } from ${JSON.stringify(join(respDir, 'TopLevel', f))};`),
    `export { default as SimulatePage } from ${JSON.stringify(join(root, 'resources/js/Pages/Simulate/Index.jsx'))};`,
].join('\n'));
const out = join(dir, 'bundle.mjs');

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
        '@/Layouts/AuthenticatedLayout': layoutStub,
        '@': join(root, 'resources/js'),
        '@inertiajs/react': stub,
    },
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const mod = await import(pathToFileURL(out).href);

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

const count = (html, needle) => html.split(needle).length - 1;
const SIMULATE_LINK = 'href="/__route__/simulate"';
const CREDIT_SIM_LINK = 'href="/__route__/credit-simulator.internal"';

// Profiles that had «Simulador de Crédito» (all of them before LF-100246)
// must now have a single «Simular». The CEO-style credit area is the exception:
// those profiles get «Simular» in «Área Comercial».
const MUST_HAVE_SIMULATE = [
    'AcademyDirector', 'AdministrativeCoordinator', 'Consultant', 'Coordinator', 'CreditManager',
    'CreditTeamManager', 'FinancialDirector', 'JuniorDistrictDirector', 'MarketingDirector',
    'MockConsultant', 'RealEstateAgent', 'TeamDirector', 'Trainee', 'Trainer',
];

const render = (Component, props = {}) => renderToStaticMarkup(React.createElement(Component, { isOpen: true, user: { roles: [] }, ...props }));

// Insurance and credit-only users both get the card.
for (const can_access_insurance of [true, false]) {
    globalThis.__pageProps = { auth: { user: { roles: [], can_access_insurance } } };
    const who = can_access_insurance ? 'insurance user' : 'credit-only user';

    for (const f of flat) {
        const name = f.replace(/Responsibilities\.jsx$/, '');
        const html = render(mod[exportName(f, 'Flat_')]);
        check(`${name} (${who}): no separate «Simulador de Crédito» card`, () => {
            assert.ok(!html.includes('>Simulador de Crédito<'), 'card title still rendered');
            assert.ok(!html.includes(CREDIT_SIM_LINK), 'direct link to the credit simulator still rendered');
        });
        if (MUST_HAVE_SIMULATE.includes(name)) {
            check(`${name} (${who}): exactly one «Simular», opening the Simuladores page`, () =>
                assert.strictEqual(count(html, SIMULATE_LINK), 1, `found ${count(html, SIMULATE_LINK)} in:\n${html}`));
        }
    }

    for (const f of topLevel) {
        const html = render(mod[exportName(f, 'Top_')], { userRole: 'CEO', user: { roles: ['CEO'] } });
        check(`area ${f} (${who}): no separate «Simulador de Crédito» card`, () =>
            assert.ok(!html.includes('>Simulador de Crédito<') && !html.includes(CREDIT_SIM_LINK)));
    }

    check(`CEO areas (${who}): «Simular» in «Área Comercial», and only there`, () => {
        const commercial = render(mod.Top_CommercialResponsibilities, { userRole: 'CEO', user: { roles: ['CEO'] } });
        assert.strictEqual(count(commercial, SIMULATE_LINK), 1);
        const credit = render(mod.Top_CreditManagementResponsibilities, { userRole: 'CEO', user: { roles: ['CEO'] } });
        assert.strictEqual(count(credit, SIMULATE_LINK), 0);
    });
}

// «Simular» never redirects to an external portal any more, whatever the old
// homepage prop says.
check('«Simular» ignores the old external redirect', () => {
    globalThis.__pageProps = {
        auth: { user: { roles: ['Consultant'], can_access_insurance: true } },
        homepageSimulateUrlNormal: 'https://online.realvidaseguros.pt/AreaReservada/Login/defaultAgente.aspx',
    };
    const html = render(mod.Flat_ConsultantResponsibilities);
    assert.ok(!html.includes('realvidaseguros'), 'external portal on the homepage');
    assert.strictEqual(count(html, SIMULATE_LINK), 1);
});

// The Simuladores page (signed in).
const PORTAL = 'https://online.realvidaseguros.pt/AreaReservada/Login/defaultAgente.aspx';
const INSURANCE_ROUTES = ['simulate.vh', 'simulate.vp', 'simulate.health.rvs', 'simulate.personal-accidents'];
const page = (props, can_access_insurance = true) => {
    globalThis.__pageProps = { auth: { user: { roles: ['Consultant'], can_access_insurance } } };
    return render(mod.SimulatePage, props);
};

check('Simuladores: insurance + credit + Real Vida fallback for an insurance user', () => {
    const html = page({ canAccessInsurance: true, realVidaPortalUrl: PORTAL });
    for (const r of INSURANCE_ROUTES) assert.ok(html.includes(`href="/__route__/${r}"`), `no link to ${r}`);
    assert.ok(html.includes(CREDIT_SIM_LINK), 'no credit simulator');
    assert.ok(html.includes('Problemas com os simuladores?'));
    assert.ok(html.includes('Simular no portal da Real Vida'));
    assert.match(html, new RegExp(`<a href="${PORTAL.replace(/[.?]/g, '\\$&')}" target="_blank" rel="noopener noreferrer"`));
});

check('Simuladores: no fallback link when there is no portal address', () => {
    const html = page({ canAccessInsurance: true, realVidaPortalUrl: null });
    assert.ok(!html.includes('Real Vida'));
    assert.ok(html.includes(CREDIT_SIM_LINK));
});

check('Simuladores: a credit-only user sees only the credit section', () => {
    const html = page({ canAccessInsurance: false, realVidaPortalUrl: null }, false);
    for (const r of INSURANCE_ROUTES) assert.ok(!html.includes(`/__route__/${r}"`), `unexpected link to ${r}`);
    assert.ok(!html.includes('Qual é o seguro que queres simular?'));
    assert.ok(html.includes('Qual o crédito que queres simular?'));
    assert.ok(html.includes(CREDIT_SIM_LINK));
});

if (failures) {
    console.log(`\n${failures} failing`);
    process.exit(1);
}
console.log('\nall passing');
