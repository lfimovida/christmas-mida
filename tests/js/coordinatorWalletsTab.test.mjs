// LF-100408 — a coordenação passa a VER as carteiras (decisão do André, 29/09).
//
// PORQUE EXISTE. O /painel/carteiras já aceitava os papéis de coordenação, mas
// nenhum painel deles desenhava o WalletsDashboard: o Coordenador Nacional
// abria a rota e via o separador de equipa. Agora os dois painéis de
// coordenação têm o separador «Carteiras» e, com reference = 'wallets',
// desenham as carteiras — com os nomes que o servidor manda (só da rede).
//
// Âncora: com outra reference o painel continua a desenhar o separador de
// equipa, e não as carteiras.
//
// Correr: `node tests/js/coordinatorWalletsTab.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel' } };
export const usePage = () => ({ props: { objectiveShortcuts: [] } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;
const CHART_STUB = `export const Bar = () => null; export const Line = () => null; export const Doughnut = () => null; export const Pie = () => null;`;

globalThis.route = (name, params = {}) => `/__route__/${name}?${new URLSearchParams(params)}`;
globalThis.window = { location: { search: '', pathname: '/painel/carteiras', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'coord-wallets-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const chartStub = join(dir, 'chart-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(chartStub, CHART_STUB);

const compile = async (component) => {
    const out = join(dir, `${component}.mjs`);
    await build({
        entryPoints: [join(root, `resources/js/Components/Dashboard/${component}.jsx`)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub, 'react-chartjs-2': chartStub },
        banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
    });
    return (await import(pathToFileURL(out).href)).default;
};

const walletsPayload = {
    global: { wallet_value: 1234.56 },
    by_user: {
        wallet_values: [{
            id: 42, name: 'Ana Carteira Silvestre', email: null, wallet_value: 1234.56, policy_count: 1, avatar: null,
            wallet_unlocked: false, wallet_supported: true, register_date: null, unlock_start_date: null,
            current_api: 0, required_api: 0, api_percentage: 0,
        }],
        expected_payments: [],
        cancelled_wallet: {},
    },
};

for (const [component, role] of [['NationalCoordinatorDashboard', 'NationalCoordinator'], ['CoordinatorDashboard', 'Coordinator']]) {
    const Dashboard = await compile(component);
    const render = (reference, resultados) => renderToStaticMarkup(React.createElement(Dashboard, { role, reference, resultados }));

    test(`${component}: o separador «Carteiras» leva a /painel/carteiras e desenha as carteiras com o nome`, () => {
        const html = render('wallets', walletsPayload);
        assert.match(html, /href="\/__route__\/dashboard\.wallets\?"[^>]*>(?:(?!<\/a>).)*Carteiras/s);
        assert.ok(html.includes('Carteiras por Utilizador'), 'o WalletsDashboard foi desenhado');
        assert.ok(html.includes('Ana Carteira Silvestre'), 'com o nome que o servidor mandou');
    });

    test(`${component}: noutro separador desenha a equipa, não as carteiras (âncora)`, () => {
        const html = render('des', walletsPayload);
        assert.ok(html.length > 0, 'o separador de equipa desenhou alguma coisa');
        assert.ok(!html.includes('Carteiras por Utilizador'));
    });
}
