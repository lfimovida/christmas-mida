// LF-1398 — o cartão «Recrutamento» da página inicial abre a lista de
// candidatos (+ adicionar) para toda a hierarquia que recruta — DE, DDJ,
// Coordenador, Coordenador Nacional, CEO, Diretor de Operações — e fica em
// «em breve» só para quem não tem direitos de recrutamento.
//
// Renderiza o HTML REAL dos componentes de responsabilidades que cada página
// inicial usa (DE, DDJ e a Área Comercial dos perfis de topo) e o cartão em si.
//
// Correr: `node tests/js/recruitmentCard.test.mjs`.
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

// Os cartões são <Link> do Inertia: o stub devolve uma âncora simples para a
// rota-alvo aparecer no HTML. usePage() sem auth — o cartão tem de funcionar
// com o `user` que o componente-pai lhe passa.
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;

globalThis.route = (name) => '/__route__/' + name;
// Outros cartões das mesmas páginas lêem window.Laravel / window.location.
globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };

const homepageDir = join(root, 'resources/js/Components/Homepage');
const dir = bundleDir('recruitment-card-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const entry = join(dir, 'entry.jsx');
writeFileSync(entry, `
export { default as Card } from ${JSON.stringify(join(homepageDir, 'ResponsibilityCards/Recruitment.jsx'))};
export { default as TeamDirector } from ${JSON.stringify(join(homepageDir, 'Responsibilities/TeamDirectorResponsibilities.jsx'))};
export { default as JuniorDistrictDirector } from ${JSON.stringify(join(homepageDir, 'Responsibilities/JuniorDistrictDirectorResponsibilities.jsx'))};
export { default as Commercial } from ${JSON.stringify(join(homepageDir, 'Responsibilities/TopLevel/CommercialResponsibilities.jsx'))};
`);
const out = join(dir, 'recruitment.mjs');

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

const CANDIDATES = '/__route__/academy.candidates.index"';
const COMING_SOON = '/__route__/coming-soon?feature=Recrutamento"';

const render = (Component, roles, userRole, extra = {}) =>
    renderToStaticMarkup(React.createElement(Component, { isOpen: true, user: { roles }, userRole, ...extra }));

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

// A página inicial de cada papel da hierarquia leva à lista de candidatos.
const HOMEPAGES = [
    ['TeamDirector', 'TeamDirector'],
    ['JuniorDistrictDirector', 'JuniorDistrictDirector'],
    ['Commercial', 'CEO'],
    ['Commercial', 'SuperAdmin'],
    ['Commercial', 'NationalCoordinator'],
    ['Commercial', 'Coordinator'],
    ['Commercial', 'OperationsDirector'],
];

for (const [component, role] of HOMEPAGES) {
    // Os papéis chegam como strings (share do Inertia) ou como { name }.
    for (const roles of [[role], [{ name: role }]]) {
        const userRole = role === 'SuperAdmin' ? 'CEO' : role;
        const html = render(mod[component], roles, userRole);
        check(`${component}: ${role} (${typeof roles[0]}) — «Recrutamento» abre a lista de candidatos`, () => {
            assert.ok(html.includes('Recrutamento'), `sem cartão «Recrutamento» em:\n${html}`);
            assert.ok(html.includes(CANDIDATES), `sem ligação a academy.candidates.index em:\n${html}`);
            assert.ok(!html.includes(COMING_SOON), 'ainda aponta para «em breve»');
        });
    }
}

// O DE fica com UM cartão para a lista (o «Candidatos à Academia» saiu).
check('TeamDirector: só um cartão leva à lista de candidatos', () => {
    const html = render(mod.TeamDirector, ['TeamDirector'], 'TeamDirector');
    assert.equal(html.split(CANDIDATES).length - 1, 1, 'esperava exatamente uma ligação à lista');
    assert.ok(!html.includes('Candidatos<br/>à Academia'), 'o cartão «Candidatos à Academia» ainda está no DE');
});

// Quem não recruta não vê o cartão: o destino dele seria «em breve», e
// desde o LF-100369 (G7) um cartão que só leva a «em breve» não se desenha.
for (const role of ['Consultant', 'FinancialDirector', 'Trainee']) {
    check(`Cartão: ${role} não vê o cartão (nem lista, nem «em breve»)`, () => {
        const withList = renderToStaticMarkup(React.createElement(mod.Card, { user: { roles: ['TeamDirector'] } }));
        assert.ok(withList.includes(CANDIDATES), 'âncora: quem recruta vê o cartão');
        const html = renderToStaticMarkup(React.createElement(mod.Card, { user: { roles: [role] } }));
        assert.equal(html, '', `esperava nada em:\n${html}`);
    });
}

// Sem utilizador nenhum (nem por prop nem por usePage) não se abre a lista.
check('Cartão: sem utilizador não aparece', () => {
    const html = renderToStaticMarkup(React.createElement(mod.Card, {}));
    assert.ok(!html.includes(CANDIDATES));
    assert.ok(!html.includes(COMING_SOON));
});

if (failures) {
    console.log(`\n${failures} failing`);
    process.exit(1);
}
console.log('\nall passing');
