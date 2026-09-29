// LF-100308 — o cartão «Registos Internos» (e o botão «Criar user» da lista
// de Staff) só aparece a quem o servidor deixa registar utilizadores.
//
// A decisão NÃO é tomada no browser: o servidor partilha `canRegisterStaff`
// (StaffManagementAccess::canRegister, a mesma função que guarda
// /equipa/criar), e o cartão lê esse prop. Aqui renderiza-se o HTML REAL das
// páginas iniciais que desenham o cartão, com o prop a `true` e a `false`,
// e com o papel de quem o via antes (DE, DDJ, CEO, …).
//
// Correr: `node tests/js/staffRegistrationsCard.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// usePage() devolve os props que o teste põe em globalThis.__pageProps.
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__pageProps ?? {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };

const homepageDir = join(root, 'resources/js/Components/Homepage');
const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'staff-registrations-card-'));
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const entry = join(dir, 'entry.jsx');
const R = (p) => JSON.stringify(join(homepageDir, p));
writeFileSync(entry, `
export { default as Card } from ${R('ResponsibilityCards/StaffRegistrations.jsx')};
export { default as TeamDirector } from ${R('Responsibilities/TeamDirectorResponsibilities.jsx')};
export { default as JuniorDistrictDirector } from ${R('Responsibilities/JuniorDistrictDirectorResponsibilities.jsx')};
export { default as Coordinator } from ${R('Responsibilities/CoordinatorResponsibilities.jsx')};
export { default as MarketingDirector } from ${R('Responsibilities/MarketingDirectorResponsibilities.jsx')};
export { default as AdministrativeCoordinator } from ${R('Responsibilities/AdministrativeCoordinatorResponsibilities.jsx')};
export { default as FinancialDirector } from ${R('Responsibilities/FinancialDirectorResponsibilities.jsx')};
export { default as Commercial } from ${R('Responsibilities/TopLevel/CommercialResponsibilities.jsx')};
`);
const out = join(dir, 'staff-registrations.mjs');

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
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const mod = await import(pathToFileURL(out).href);

const TITLE = 'Registos Internos';

const render = (Component, role, canRegisterStaff) => {
    const user = { roles: [role] };
    globalThis.__pageProps = { auth: { user }, canRegisterStaff };
    return renderToStaticMarkup(React.createElement(Component, { isOpen: true, user, userRole: role }));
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

// Cada página inicial que importa o cartão, com o papel que a usa.
const HOMEPAGES = [
    ['TeamDirector', 'TeamDirector'],
    ['JuniorDistrictDirector', 'JuniorDistrictDirector'],
    ['Coordinator', 'Coordinator'],
    ['MarketingDirector', 'MarketingDirector'],
    ['AdministrativeCoordinator', 'AdministrativeCoordinator'],
    ['FinancialDirector', 'FinancialDirector'],
    ['Commercial', 'CEO'],
    ['Commercial', 'OperationsDirector'],
    ['Commercial', 'NationalCoordinator'],
];

for (const [component, role] of HOMEPAGES) {
    // Âncora positiva: com o servidor a dizer «pode», o cartão aparece —
    // senão o «escondido» abaixo passaria por o cartão nunca ser desenhado.
    check(`${component} (${role}): servidor diz «pode» → cartão desenhado`, () => {
        const html = render(mod[component], role, true);
        assert.ok(html.includes(TITLE), `sem «${TITLE}» em:\n${html}`);
    });
    check(`${component} (${role}): servidor diz «não pode» → sem cartão`, () => {
        const html = render(mod[component], role, false);
        assert.ok(!html.includes(TITLE), `«${TITLE}» desenhado sem permissão`);
    });
}

// O papel no browser não abre a porta: um DE sem o prop continua sem cartão,
// mesmo que a lista antiga de papéis (hasStaffManagementAccess) o incluísse.
check('Cartão sozinho: prop ausente → nada', () => {
    globalThis.__pageProps = { auth: { user: { roles: ['CEO'] } } };
    const html = renderToStaticMarkup(React.createElement(mod.Card, {}));
    assert.equal(html, '');
});

if (failures) {
    console.log(`\n${failures} failing`);
    process.exit(1);
}
console.log('\nall passing');
