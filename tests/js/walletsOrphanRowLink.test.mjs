// LF-100407 — a linha «N/A» das apólices sem dono não tem link para a lista.
//
// PORQUE EXISTE. As apólices cujo dono foi apagado (a FK põe user_id a NULL)
// juntam-se numa linha com id vazio. No detalhe dessa linha, o link
// «N apólices» ia para /propostas?user_id= — e um user_id vazio não filtra,
// portanto abria a lista de toda a gente com o texto «3 apólices». Sem id, o
// detalhe mostra só a contagem, como já faz a vista anonimizada.
//
// Usa o reactHarness porque o detalhe só existe DEPOIS de um clique na linha.
// Âncora: a linha de uma pessoa real continua a ter o link, com o id dela.
//
// Correr: `node tests/js/walletsOrphanRowLink.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { build } from 'esbuild';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { render, act } from './reactHarness.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const INERTIA_STUB = `
import React from 'react';
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const usePage = () => ({ props: { routeAccess: { reviewProposals: true } } });
// LF-100709 — a lista por utilizador é paginada e escreve ?pagina= pelo router.
export const router = { page: { url: '/painel/carteiras' }, replaceState(page) { this.page = page; } };
`;
// Desde o LF-1376 (#343) o WalletsDashboard tem um ⓘ (InfoTip) em cada título.
// O InfoTip real traz o Radix, cujo react-remove-scroll faz `require('react')`
// em CommonJS — o que um bundle ESM com o react externo não sabe resolver. Os
// outros testes de painéis trocam-no por este stub; aqui também.
const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;
const CHART_STUB = `export const Bar = () => null;`;

globalThis.route = (name, params = {}) => {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) search.append(key, String(value ?? ''));
    return `/__route__/${name}?${search}`;
};

const dir = bundleDir('wallets-orphan-');
const inertiaStub = join(dir, 'inertia-stub.js');
const chartStub = join(dir, 'chart-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(chartStub, CHART_STUB);
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'wallets.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/WalletsDashboard.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub, 'react-chartjs-2': chartStub },
    plugins: [{
        name: 'infotip-stub',
        setup(b) { b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub })); },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const WalletsDashboard = (await import(pathToFileURL(out).href)).default;

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const all = (tree, pred) => { const found = []; walk(tree, (n) => { if (pred(n)) found.push(n); }); return found; };

const row = (id, name, value, count) => ({
    id, name, email: null, wallet_value: value, policy_count: count, avatar: null,
    wallet_unlocked: false, wallet_supported: false, register_date: null, unlock_start_date: null,
    current_api: 0, required_api: null, api_percentage: null,
});

const resultados = {
    global: { wallet_value: 1234.56 + 987654.32 },
    by_user: {
        wallet_values: [row(42, 'Ana Com Dono', 1234.56, 1), row('', 'N/A', 987654.32, 3)],
        expected_payments: [],
        cancelled_wallet: {},
    },
};

// Abre o detalhe da linha cujo nome é `name` e devolve os links «N apólices».
const policyLinksAfterClicking = (name) => {
    const tree = render(React.createElement(WalletsDashboard, { resultados }));
    const card = all(tree, (n) => typeof n.props?.onClick === 'function' && n.type === 'div' && textOf(n).includes(name))
        .pop();
    assert.ok(card, `a linha «${name}» existe na lista`);
    act(() => { card.props.onClick(); });
    assert.ok(textOf(tree).includes(`Carteira: ${name}`), `o detalhe de «${name}» abriu`);

    return {
        text: textOf(tree),
        links: all(tree, (n) => n.type === 'a' && /apólices?$/.test(textOf(n).trim())).map((a) => a.props.href),
    };
};

test('a linha de uma pessoa real mantém o link filtrado pelo id dela', () => {
    const { links } = policyLinksAfterClicking('Ana Com Dono');
    assert.strictEqual(links.length, 1);
    assert.match(links[0], /[?&]user_id=42(&|$)/);
});

test('a linha «N/A» sem id mostra a contagem sem link', () => {
    const { text, links } = policyLinksAfterClicking('N/A');
    assert.ok(text.includes('3 apólices'), 'a contagem continua visível');
    assert.deepStrictEqual(links, [], 'um user_id vazio abriria a lista de toda a gente');
});
