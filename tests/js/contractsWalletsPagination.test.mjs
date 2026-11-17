// LF-100709 — «Consulta de Contratos» e «Carteiras por Utilizador» paginadas
// no cliente, num render real (reactHarness): o tamanho e o intervalo da
// página, ?pagina= pelo router do Inertia, a volta à página 1 ao
// mudar um filtro, e as contagens/totais que NÃO dependem da página.
//
// Correr: `node tests/js/contractsWalletsPagination.test.mjs`.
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
const dir = bundleDir('contracts-wallets-pagination-');

const STUBS = {
    '@inertiajs/react': `
        import React from 'react';
        export const router = {
            gets: [],
            get(url, data) { this.gets.push({ url, data }); },
            visit() {}, post() {}, reload() {},
            page: { component: 'X', url: '/', props: {} },
            replaceState(page) { this.page = page; window.history.replaceState(page, '', page.url); },
            on(event, callback) {
                window.addEventListener('inertia:' + event, callback);
                return () => window.removeEventListener('inertia:' + event, callback);
            },
        };
        export const usePage = () => ({ url: window.inertiaUrl, props: { auth: { user: { name: 'T' } }, routeAccess: { reviewProposals: true } } });
        export const Link = ({ children, ...p }) => React.createElement('a', p, children);
        export const Head = () => null;`,
    '@/Layouts/AuthenticatedLayout': `
        import React from 'react';
        export default ({ children }) => React.createElement('main', null, children);`,
    'react-chartjs-2': `export const Bar = () => null;`,
    '../UserAvatar': `export default () => null;`,
    '@/Components/InfoTip': `
        import React from 'react';
        export default ({ children }) => React.createElement('span', null, children);`,
};
const stubPath = (k) => join(dir, k.replace(/[^\w]/g, '_') + '.jsx');
for (const [k, v] of Object.entries(STUBS)) writeFileSync(stubPath(k), v);
const stubPlugin = {
    name: 'stubs',
    setup(b) { b.onResolve({ filter: /.*/ }, (args) => (STUBS[args.path] ? { path: stubPath(args.path) } : undefined)); },
};

const compile = async (entry, name) => {
    const out = join(dir, `${name}.mjs`);
    await build({
        entryPoints: [join(root, entry)],
        outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js') },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl' },
        plugins: [stubPlugin],
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
    });
    return import(pathToFileURL(out).href);
};
const Contracts = (await compile('resources/js/Pages/ConsultantContracts/Index.jsx', 'contracts')).default;
const Wallets = (await compile('resources/js/Components/Dashboard/WalletsDashboard.jsx', 'wallets')).default;
// O mesmo módulo do stub que os dois bundles importaram não é partilhado
// (cada bundle tem a sua cópia), por isso o router lê-se pelo histórico.

globalThis.route = (name, id) => `/__route__/${name}${id !== undefined ? '/' + id : ''}`;
let replaced = [];
function setUrl(path) {
    const u = new URL(path, 'https://lf.test');
    const events = new EventTarget();
    globalThis.window = {
        inertiaUrl: path,
        addEventListener: events.addEventListener.bind(events),
        removeEventListener: events.removeEventListener.bind(events),
        dispatchEvent: events.dispatchEvent.bind(events),
        location: { href: u.toString(), search: u.search },
        history: {
            state: { inertia: true },
            back() {},
            replaceState(state, _t, url) {
                replaced.push({ state, url });
                const n = new URL(url, 'https://lf.test');
                window.location.href = n.toString();
                window.location.search = n.search;
            },
        },
        matchMedia: () => ({ matches: true }),
    };
}

function restoreInertiaUrl(url) {
    const page = { component: 'X', url, props: {} };
    window.history.replaceState(page, '', url);
    window.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page } }));
}

const walk = (n, fn) => { for (const c of n.children ?? []) { fn(c); walk(c, fn); } };
const all = (t, p) => { const o = []; walk(t, (n) => { if (p(n)) o.push(n); }); return o; };
const textOf = (n) => (n.text !== undefined ? n.text : (n.children ?? []).map(textOf).join(''));
const byLabel = (t, label) => all(t, (n) => n.type === 'button' && n.props['aria-label'] === label)[0];

// Um anfitrião que deixa o teste trocar os props sem remontar (o que o
// Inertia faz com preserveState depois de um router.get).
let setHostProps;
function Host({ Comp, initial }) {
    const [p, setP] = React.useState(initial);
    setHostProps = setP;
    return React.createElement(Comp, p);
}
const mount = (Comp, initial) => render(React.createElement(Host, { Comp, initial }));

// ---------------------------------------------------------------- Contratos
const C = (n, status = 'pendente') => Array.from({ length: n }, (_, i) => ({ id: i + 1, name: `Consultor ${i + 1}`, status, role_label: 'Consultor' }));
const contractProps = (consultants, estado = null) => ({
    consultants,
    counts: { total: 60, finalizado: 20, pendente: 40, rejeitado: 0 },
    filters: { estado },
    statuses: ['finalizado', 'pendente', 'rejeitado'],
    roles: [],
});
const rows = (t) => all(t, (n) => n.type === 'a' && /^\/__route__\/consultant-contracts\.show\//.test(n.props.href ?? ''));

test('contratos: 60 pessoas → 25 na página 1 de 3; os separadores contam as 60', () => {
    replaced = []; setUrl('/painel/consulta-contratos');
    const tree = mount(Contracts, contractProps(C(60)));
    assert.equal(rows(tree).length, 25);
    assert.match(textOf(tree), /1–25 de 60/);
    assert.equal(byLabel(tree, 'Página 1').props['aria-current'], 'page');
    // as contagens vêm do servidor, sobre a lista filtrada inteira
    assert.match(textOf(tree), /Todos60/);
    assert.match(textOf(tree), /Pendentes40/);
    tree.unmount();
});

test('contratos: seguinte → página 2 na URL (pelo router), as linhas 26–50, contagens iguais', () => {
    replaced = []; setUrl('/painel/consulta-contratos?nome=ana');
    const tree = mount(Contracts, contractProps(C(60)));
    act(() => byLabel(tree, 'Página seguinte').props.onClick());
    assert.match(textOf(tree), /26–50 de 60/);
    const nomes = rows(tree).map(textOf);
    assert.equal(nomes.length, 25);
    assert.ok(nomes[0].startsWith('Consultor 26'));
    assert.equal(replaced.at(-1).url, '/painel/consulta-contratos?nome=ana&pagina=2', 'os outros filtros ficam');
    assert.equal(replaced.at(-1).state.url, '/painel/consulta-contratos?nome=ana&pagina=2', 'a página do Inertia também');
    assert.match(textOf(tree), /Todos60/);
    act(() => byLabel(tree, 'Página 3').props.onClick());
    assert.equal(rows(tree).length, 10);
    tree.unmount();
});

test('paginator: o intervalo de quatro dígitos agrupa os milhares com ponto', () => {
    setUrl('/painel/consulta-contratos?pagina=49');
    const tree = mount(Contracts, contractProps(C(1234)));
    assert.match(textOf(tree), /1\.201–1\.225 de 1\.234/);
    tree.unmount();
});

test('paginator: o intervalo de seis dígitos agrupa os milhares com ponto', async () => {
    const { default: Pagination } = await compile('resources/js/Components/Pagination.jsx', 'pagination');
    const tree = render(React.createElement(Pagination, {
        page: 4939,
        pageCount: 4939,
        range: { from: 123451, to: 123456, total: 123456 },
    }));
    const rangeLabel = all(tree, (n) => n.props?.['aria-live'] === 'polite')[0];
    assert.equal(textOf(rangeLabel), '123.451–123.456 de 123.456');
    tree.unmount();
});

test('contratos: ?pagina=2 ao abrir abre a 2; ?pagina=99 é corrigida para a última', () => {
    replaced = []; setUrl('/painel/consulta-contratos?pagina=2');
    let tree = mount(Contracts, contractProps(C(60)));
    assert.match(textOf(tree), /26–50 de 60/);
    tree.unmount();
    const invalidUrl = '/painel/consulta-contratos?cargo=Consultant&pagina=99';
    replaced = []; setUrl(invalidUrl);
    let nextFrame;
    window.requestAnimationFrame = (callback) => {
        nextFrame = callback;
        return 1;
    };
    window.cancelAnimationFrame = () => {};
    tree = mount(Contracts, contractProps(C(60)));
    assert.match(textOf(tree), /51–60 de 60/);
    act(() => nextFrame());
    assert.equal(window.location.search, '?cargo=Consultant&pagina=3');
    act(() => restoreInertiaUrl(invalidUrl));
    assert.equal(replaced.at(-1).url, '/painel/consulta-contratos?cargo=Consultant&pagina=3');
    assert.equal(replaced.at(-1).state.url, replaced.at(-1).url);
    tree.unmount();
});

test('contratos: escolher um estado volta à página 1 (não só à última que exista)', () => {
    replaced = []; setUrl('/painel/consulta-contratos?pagina=3');
    const tree = mount(Contracts, contractProps(C(60)));
    assert.match(textOf(tree), /51–60 de 60/, 'premissa');
    const tab = all(tree, (n) => n.type === 'button' && textOf(n).startsWith('Pendentes'))[0];
    act(() => tab.props.onClick());
    // o servidor responde com as 40 pendentes (2 páginas): sem a volta à 1, a
    // página 3 seria só corrigida para a 2 e o defeito ficava escondido
    act(() => setHostProps(contractProps(C(40), 'pendente')));
    assert.match(textOf(tree), /1–25 de 40/);
    assert.ok(rows(tree).map(textOf)[0].startsWith('Consultor 1'));
    tree.unmount();
});

test('contratos: escolher um cargo volta à página 1', () => {
    replaced = []; setUrl('/painel/consulta-contratos?pagina=3');
    const props = { ...contractProps(C(60)), roles: [{ value: 'de', label: 'DE' }] };
    const tree = mount(Contracts, props);
    assert.match(textOf(tree), /51–60 de 60/, 'premissa');
    const select = all(tree, (n) => n.type === 'select' && n.props.id === 'contracts-role')[0];
    act(() => select.props.onChange({ target: { value: 'de' } }));
    act(() => setHostProps({ ...props, consultants: C(40), filters: { cargo: 'de' } }));
    assert.match(textOf(tree), /1–25 de 40/);
    tree.unmount();
});

test('contratos: procurar pelo nome volta à página 1 (depois da pausa de 350 ms)', async () => {
    replaced = []; setUrl('/painel/consulta-contratos?pagina=3');
    const tree = mount(Contracts, contractProps(C(60)));
    assert.match(textOf(tree), /51–60 de 60/, 'premissa');
    const input = all(tree, (n) => n.type === 'input' && n.props.placeholder === 'Procurar pelo nome…')[0];
    act(() => input.props.onChange({ target: { value: 'cons' } }));
    await act(() => new Promise((r) => setTimeout(r, 450)));
    act(() => setHostProps(contractProps(C(40))));
    assert.match(textOf(tree), /1–25 de 40/);
    tree.unmount();
});

test('contratos: 25 ou menos → sem navegação; nenhuma → a mensagem de vazio', () => {
    replaced = []; setUrl('/painel/consulta-contratos');
    let tree = mount(Contracts, contractProps(C(25)));
    assert.equal(rows(tree).length, 25);
    assert.equal(all(tree, (n) => n.type === 'nav').length, 0);
    tree.unmount();
    tree = mount(Contracts, contractProps([]));
    assert.match(textOf(tree), /Ninguém encontrado com estes filtros/);
    tree.unmount();
});

// ---------------------------------------------------------------- Carteiras
const U = (n) => Array.from({ length: n }, (_, i) => ({
    id: i + 1, name: `Pessoa ${String(i + 1).padStart(2, '0')}`, wallet_value: 1000 - i, policy_count: 1, avatar: null,
}));
const walletProps = (n) => ({
    resultados: {
        global: { wallet_value: 0, portfolio_value: 0, paid_value: 0, total_expected_payments: 98765.43 },
        by_user: { wallet_values: U(n), expected_payments: [], cancelled_wallet: {} },
        chart: { data: [], labels: [] },
    },
});
const walletCards = (t) => all(t, (n) => n.type === 'div' && typeof n.props?.onClick === 'function' && /Clique para ver detalhes/.test(textOf(n)));

test('carteiras: 30 pessoas → 12 por página (3 páginas), o total global não muda de página para página', () => {
    replaced = []; setUrl('/painel/carteiras');
    const tree = mount(Wallets, walletProps(30));
    assert.equal(walletCards(tree).length, 12);
    assert.match(textOf(tree), /1–12 de 30/);
    const total = /98\.765,43\s€/;
    assert.match(textOf(tree), total);
    act(() => byLabel(tree, 'Página 3').props.onClick());
    assert.equal(walletCards(tree).length, 6);
    assert.ok(textOf(walletCards(tree)[0]).includes('Pessoa 25'), 'a ordem por valor mantém-se');
    assert.match(textOf(tree), total);
    assert.equal(replaced.at(-1).url, '/painel/carteiras?pagina=3');
    tree.unmount();
});

test('carteiras: abrir uma pessoa e «Voltar» regressa à mesma página', () => {
    replaced = []; setUrl('/painel/carteiras?pagina=2');
    const tree = mount(Wallets, walletProps(30));
    assert.match(textOf(tree), /13–24 de 30/);
    act(() => walletCards(tree)[0].props.onClick());
    assert.match(textOf(tree), /Carteira: Pessoa 13/);
    const back = all(tree, (n) => n.type === 'button' && textOf(n).includes('Voltar'))[0];
    act(() => back.props.onClick());
    assert.match(textOf(tree), /13–24 de 30/);
    tree.unmount();
});

test('carteiras: 12 ou menos → sem navegação (âncora: os 12 cartões estão lá)', () => {
    replaced = []; setUrl('/painel/carteiras');
    const tree = mount(Wallets, walletProps(12));
    assert.equal(walletCards(tree).length, 12);
    assert.equal(all(tree, (n) => n.type === 'nav').length, 0);
    tree.unmount();
});
