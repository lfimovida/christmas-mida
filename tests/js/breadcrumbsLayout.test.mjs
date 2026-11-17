// LF-1413 — breadcrumbs com «Voltar» em todas as páginas autenticadas, exceto
// a página inicial; um breadcrumb nunca liga a uma página que o papel não abre.
//
// Duas partes: a lib pura (lib/breadcrumbs.js) e o AuthenticatedLayout real
// renderizado (o componente está lá, ou não, e a secção segue routeAccess).
//
// Correr: `node tests/js/breadcrumbsLayout.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.__page = { props: {}, component: 'Documents/Index', url: '/documentos' };
globalThis.__currentRoute = 'documents';
globalThis.__knownRoutes = null; // null = todas existem

// Ziggy: route() sem argumentos devolve o Router (current/has); com nome, o URL.
globalThis.route = (name) => {
    if (name === undefined) {
        return {
            current: () => globalThis.__currentRoute,
            has: (n) => globalThis.__knownRoutes === null || globalThis.__knownRoutes.includes(n),
        };
    }
    return '/__route__/' + name;
};
globalThis.window = { location: { search: '', pathname: '/', origin: 'http://localhost' }, history: { state: {}, replaceState() {}, back() {} } };

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, on() { return () => {}; } };
export const usePage = () => globalThis.__page;
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
const DROPDOWN_STUB = `
const Dropdown = () => null;
Dropdown.Trigger = () => null;
Dropdown.Content = () => null;
Dropdown.Link = () => null;
export default Dropdown;
`;

const dir = bundleDir('breadcrumbs-');
const stub = (name, src) => { const p = join(dir, `${name}.js`); writeFileSync(p, src); return p; };
const inertia = stub('inertia', INERTIA_STUB);
const nothing = stub('nothing', NULL_STUB);
const dropdown = stub('dropdown', DROPDOWN_STUB);

const opts = (entry, out) => ({
    entryPoints: [entry],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertia },
    plugins: [{
        name: 'stubs',
        setup(b) {
            b.onResolve({ filter: /Components\/Dropdown$/ }, () => ({ path: dropdown }));
            b.onResolve({ filter: /Components\/(NewsContainer|SeoHead|ApplicationLogo|Tickets\/NewTicketModal)$/ }, () => ({ path: nothing }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const layoutOut = join(dir, 'layout.mjs');
await build(opts(join(root, 'resources/js/Layouts/AuthenticatedLayout.jsx'), layoutOut));
const libOut = join(dir, 'lib.mjs');
await build(opts(join(root, 'resources/js/lib/breadcrumbs.js'), libOut));

const { default: AuthenticatedLayout } = await import(pathToFileURL(layoutOut).href);
const lib = await import(pathToFileURL(libOut).href);

function render({ component, routeName, routeAccess = {} }) {
    globalThis.__page = { props: { routeAccess }, component, url: '/x' };
    globalThis.__currentRoute = routeName;
    const user = { name: 'Pessoa Teste', roles: ['Consultant'] };
    return renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user }, 'conteúdo'));
}

const href = (name) => '/__route__/' + name;

test('fora da página inicial o layout desenha os breadcrumbs, com «Voltar» e «Página inicial»', () => {
    const html = render({ component: 'Documents/Index', routeName: 'documents' });
    assert.match(html, /data-testid="breadcrumbs"/);
    assert.match(html, />Voltar</);
    assert.match(html, /href="\/__route__\/homepage">Página inicial</);
});

test('na página inicial não há breadcrumbs', () => {
    for (const component of ['Homepage', 'Homepage/CEO']) {
        const html = render({ component, routeName: 'homepage' });
        // Âncora: o layout desenhou-se.
        assert.match(html, /Olá Pessoa/);
        assert.doesNotMatch(html, /data-testid="breadcrumbs"/, component);
    }
});

test('a secção só é ligação quando routeAccess deixa entrar', () => {
    const allowed = render({ component: 'Documents/Edit', routeName: 'documents.edit', routeAccess: { documents: true } });
    assert.match(allowed, /href="\/__route__\/documents">Documentos</);

    for (const routeAccess of [{ documents: false }, {}, { documents: 'true' }]) {
        const refused = render({ component: 'Documents/Edit', routeName: 'documents.edit', routeAccess });
        assert.match(refused, /data-testid="breadcrumbs"/);
        assert.doesNotMatch(refused, /__route__\/documents"/, JSON.stringify(routeAccess));
        assert.doesNotMatch(refused, />Documentos</);
    }
});

test('o «Voltar» sem página anterior aponta para o último passo com ligação', () => {
    const html = render({ component: 'RealEstateProcesses/Show', routeName: 'real-estate.process.show', routeAccess: { realEstateProcesses: true } });
    assert.match(html, /<a href="\/__route__\/real-estate.processes"[^>]*>.*Voltar/s);
    const refused = render({ component: 'RealEstateProcesses/Show', routeName: 'real-estate.process.show', routeAccess: { realEstateProcesses: false } });
    assert.match(refused, /<a href="\/__route__\/homepage"[^>]*>.*Voltar/s);
});

test('buildBreadcrumbs: início › secção › página; a página actual não é ligação', () => {
    const crumbs = lib.buildBreadcrumbs({
        routeName: 'admin.houses.edit', pageTitle: 'Editar casa', routeAccess: { housingManagement: true }, href,
    });
    assert.deepStrictEqual(crumbs, [
        { label: 'Página inicial', href: '/__route__/homepage' },
        { label: 'Casas', href: '/__route__/admin.houses.index' },
        { label: 'Editar casa', href: null },
    ]);
});

test('buildBreadcrumbs: a própria página da secção não se mostra a si mesma como secção', () => {
    const crumbs = lib.buildBreadcrumbs({ routeName: 'admin.houses.index', pageTitle: 'Casas', routeAccess: { housingManagement: true }, href });
    assert.deepStrictEqual(crumbs.map((c) => c.label), ['Página inicial', 'Casas']);
    assert.strictEqual(crumbs[1].href, null);
});

test('buildBreadcrumbs: cada secção só com a SUA chave de routeAccess a true', () => {
    for (const section of lib.SECTIONS) {
        const child = section.match[0].replace('*', 'x');
        const off = lib.buildBreadcrumbs({ routeName: child, pageTitle: 'P', routeAccess: {}, href });
        assert.ok(!off.some((c) => c.href === href(section.route)), section.key);
        const on = lib.buildBreadcrumbs({ routeName: child, pageTitle: 'P', routeAccess: { [section.key]: true }, href });
        assert.ok(on.some((c) => c.href === href(section.route)), section.key);
    }
});

test('buildBreadcrumbs: uma rota que não existe no Ziggy não vira ligação', () => {
    const crumbs = lib.buildBreadcrumbs({ routeName: 'documents.edit', pageTitle: 'X', routeAccess: { documents: true }, href: () => null });
    assert.deepStrictEqual(crumbs, [{ label: 'X', href: null }]);
});

test('pageTitleFrom tira o nome da aplicação', () => {
    // LF-1728: formato novo (nome primeiro) e o antigo (marca primeiro).
    assert.strictEqual(lib.pageTitleFrom('Documentos - Grupo L&F'), 'Documentos');
    assert.strictEqual(lib.pageTitleFrom('Grupo L&F - Documentos'), 'Documentos');
    assert.strictEqual(lib.pageTitleFrom('Consultor(a) Luís Bicho - Grupo L&F'), 'Consultor(a) Luís Bicho');
    assert.strictEqual(lib.pageTitleFrom('Grupo L&F'), '');
    assert.strictEqual(lib.pageTitleFrom(''), '');
    assert.strictEqual(lib.pageTitleFrom('Outra'), 'Outra');
});

const visit = (url, authUserId = 7, component = 'Leads/Index') => lib.recordVisit({ url, component, props: { authUserId } });

test('hasInAppHistory: só com uma página anterior neste documento; o Voltar desempilha', () => {
    lib.resetVisitsForTests();
    visit('/a');
    assert.strictEqual(lib.hasInAppHistory(), false, 'primeira página do separador');
    visit('/a');
    assert.strictEqual(lib.hasInAppHistory(), false, 'a mesma página (recarregar props) não conta');
    visit('/b');
    assert.strictEqual(lib.hasInAppHistory(), true);
    visit('/a'); // Voltar do browser para /a
    assert.strictEqual(lib.hasInAppHistory(), false);
});

test('entrar a partir de uma sessão expirada: o «Voltar» não regressa ao login', () => {
    lib.resetVisitsForTests();
    visit('/leads');
    visit('/iniciar-sessao', null, 'Auth/Login'); // a sessão expirou
    visit('/leads/14'); // entrou, o servidor manda para a página pedida
    assert.strictEqual(lib.hasInAppHistory(), false, 'sem página anterior com sessão: vai ao passo de cima');
    visit('/leads');
    assert.strictEqual(lib.hasInAppHistory(), true);
});

test('páginas de autenticação com sessão (Auth/*) também recomeçam o histórico', () => {
    lib.resetVisitsForTests();
    visit('/leads');
    visit('/confirmar-password', 7, 'Auth/ConfirmPassword');
    visit('/admin/definicoes');
    assert.strictEqual(lib.hasInAppHistory(), false);
});

test('backFallback: o último passo com ligação', () => {
    assert.strictEqual(lib.backFallback([{ label: 'I', href: '/i' }, { label: 'S', href: '/s' }, { label: 'P', href: null }]), '/s');
    assert.strictEqual(lib.backFallback([{ label: 'P', href: null }]), null);
});
