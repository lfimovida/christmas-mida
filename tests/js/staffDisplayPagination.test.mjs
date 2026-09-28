// LF-100369 F6 — a Equipa paginada, vista num render real (reactHarness):
// 24 pessoas por página, «Página X de Y», o número atual com aria-current, a
// página na URL (?pagina=N por replaceState) e a volta à página 1 ao pesquisar.
// O layout e os componentes com efeitos de browser são trocados por stubs: o
// que se testa é a lista, não a moldura.
//
// Correr: `node tests/js/staffDisplayPagination.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const dir = bundleDir('staff-pagination-');

const STUBS = {
    '@inertiajs/react': `
        import React from 'react';
        // O router com a mesma replaceState do @inertiajs/core 1.2 (guarda a
        // página e escreve-a no histórico): é por ele que o URL tem de passar.
        export const router = {
            visit() {}, get() {}, post() {}, reload() {},
            page: { component: 'Staff/Display', url: '/equipa', props: {} },
            replaceState(page) { this.page = page; window.history.replaceState(page, '', page.url); },
        };
        export const usePage = () => ({ props: { canRegisterStaff: false } });
        export const Link = ({ children, ...p }) => React.createElement('a', p, children);`,
    '@/Layouts/GenericResponsibilityLayout': `
        import React from 'react';
        export default ({ children }) => React.createElement('main', null, children);`,
    '@/Components/SearchInput': `
        import React from 'react';
        export default ({ onSearch }) => React.createElement('input', { 'data-testid': 'search', onChange: (e) => onSearch(e.target.value) });`,
    '@/Components/SimpleDropdown': `
        import React from 'react';
        export default ({ optionSelectCallback }) => React.createElement('select', { 'data-testid': 'cargo', onChange: (e) => optionSelectCallback(Number(e.target.value)) });`,
    '../UserAvatar': `export default () => null;`,
};
for (const [k, v] of Object.entries(STUBS)) writeFileSync(join(dir, k.replace(/[^\w]/g, '_') + '.jsx'), v);
const stubPlugin = {
    name: 'stubs',
    setup(b) {
        b.onResolve({ filter: /.*/ }, (args) =>
            STUBS[args.path] ? { path: join(dir, args.path.replace(/[^\w]/g, '_') + '.jsx') } : undefined);
    },
};

const out = join(dir, 'display.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Staff/Display.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
    plugins: [stubPlugin],
    // dependências CJS (lucide-react, radix) fazem require('react')
    banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
});
const Display = (await import(pathToFileURL(out).href)).default;

globalThis.route = (name) => '/__route__/' + name;
let replaced = [];
function setUrl(search) {
    globalThis.window = {
        location: { href: `https://lf.test/equipa${search}`, search },
        history: {
            state: { inertia: true },
            replaceState(state, _t, url) {
                replaced.push({ state, url });
                const u = new URL(url, 'https://lf.test');
                window.location.href = u.toString();
                window.location.search = u.search;
            },
        },
    };
}

const walk = (n, fn) => { for (const c of n.children ?? []) { fn(c); walk(c, fn); } };
const all = (t, p) => { const o = []; walk(t, (n) => { if (p(n)) o.push(n); }); return o; };
const textOf = (n) => (n.text !== undefined ? n.text : (n.children ?? []).map(textOf).join(''));
const people = (t) => all(t, (n) => n.type === 'li' && all(n, (m) => m.type === 'span').length > 0 && !n.props['aria-hidden'])
    .filter((n) => textOf(n).startsWith('Pessoa'));
const byLabel = (t, label) => all(t, (n) => n.type === 'button' && n.props['aria-label'] === label)[0];

const P = (prefix, n) => Array.from({ length: n }, (_, i) => ({ id: `${prefix}${i}`, name: `Pessoa ${prefix}${i}`, role: 'R' }));
const props = { auth: { user: { roles: [] } }, consultants: P('c', 40), trainees: P('t', 20) };

test('âncora: 60 pessoas → página 1 de 3 com 24, a atual marcada', () => {
    replaced = []; setUrl('');
    const tree = render(React.createElement(Display, props));
    assert.equal(people(tree).length, 24);
    assert.match(textOf(tree), /Página 1 de 3/);
    const nav = all(tree, (n) => n.type === 'nav')[0];
    assert.equal(nav.props['aria-label'], 'Paginação');
    assert.equal(byLabel(tree, 'Página 1').props['aria-current'], 'page');
    assert.equal(byLabel(tree, 'Página 2').props['aria-current'], undefined);
    assert.equal(byLabel(tree, 'Página anterior').props.disabled, true);
});

test('seguinte → página 2 na URL por replaceState, com o estado do Inertia', () => {
    replaced = []; setUrl('');
    const tree = render(React.createElement(Display, props));
    act(() => byLabel(tree, 'Página seguinte').props.onClick());
    assert.match(textOf(tree), /Página 2 de 3/);
    const last = replaced.at(-1);
    assert.equal(last.url, '/equipa?pagina=2');
    // pelo router do Inertia: a página dele passa a ter o URL novo (senão a
    // visita seguinte repunha /equipa e o «voltar» caía na página 1)
    assert.equal(last.state.component, 'Staff/Display');
    assert.equal(last.state.url, '/equipa?pagina=2');
    // a página 3 tem as 12 que sobram, e a secção dos formandos com título
    act(() => byLabel(tree, 'Página 3').props.onClick());
    assert.equal(people(tree).length, 12);
    assert.match(textOf(tree), /Formandos/);
});

test('recarregar com ?pagina=2 abre a página 2; ?pagina=99 é corrigida para a última', () => {
    replaced = []; setUrl('?pagina=2');
    let tree = render(React.createElement(Display, props));
    assert.match(textOf(tree), /Página 2 de 3/);
    replaced = []; setUrl('?pagina=99');
    tree = render(React.createElement(Display, props));
    assert.match(textOf(tree), /Página 3 de 3/);
    assert.equal(replaced.at(-1).url, '/equipa?pagina=3');
});

test('pesquisar volta à página 1', () => {
    replaced = []; setUrl('?pagina=3');
    const tree = render(React.createElement(Display, props));
    assert.match(textOf(tree), /Página 3 de 3/);
    const search = all(tree, (n) => n.props?.['data-testid'] === 'search')[0];
    act(() => search.props.onChange({ target: { value: 'pessoa' } }));
    assert.match(textOf(tree), /Página 1 de 3/);
    act(() => search.props.onChange({ target: { value: 'pessoa t1' } }));
    // «Pessoa t1» e «Pessoa t10..t19» = 11, uma página só: sem navegação
    assert.equal(people(tree).length, 11);
    assert.equal(all(tree, (n) => n.type === 'nav').length, 0);
});

test('escolher um cargo filtra a lista e volta à página 1', () => {
    replaced = []; setUrl('?pagina=3');
    const tree = render(React.createElement(Display, props));
    assert.match(textOf(tree), /Página 3 de 3/, 'premissa: começa na página 3');
    const cargo = all(tree, (n) => n.props?.['data-testid'] === 'cargo')[0];
    // 2 = Consultores: 40 pessoas, 2 páginas — sem voltar à 1, a página 3
    // seria só corrigida para a última (2), e o defeito ficava escondido.
    act(() => cargo.props.onChange({ target: { value: '2' } }));
    assert.match(textOf(tree), /Página 1 de 2/);
    const nomes = people(tree).map(textOf);
    assert.equal(nomes.length, 24);
    assert.ok(nomes.every((n) => n.startsWith('Pessoa c')), 'só consultores');
    act(() => cargo.props.onChange({ target: { value: '18' } })); // Formandos: 20, uma página
    assert.ok(people(tree).map(textOf).every((n) => n.startsWith('Pessoa t')), 'só formandos');
    assert.equal(people(tree).length, 20);
});
