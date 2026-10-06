// LF-1380 — o dashboard do Diretor de Operações.
//
// Renderiza a ÁRVORE REAL (Components/Dashboard/OperationsDirectorDashboard.jsx)
// e verifica: (1) os nove separadores e só esses — nada de Contratos, Equipa,
// Carteiras, Pagamentos, Despesas ou Total; (2) que cada separador de empresa
// diz DE QUEM são os números: com a definição de âmbito em `rede_inteira` o
// payload não traz `scope` e o texto é o de sempre («de toda a empresa»); com
// `propria_estrutura` o servidor manda `scope` e os ⓘ da Produção e da
// Análise, o subtítulo da Produção e o aviso do Crédito passam a dizer «da tua
// estrutura»; (3) que a Análise nunca desenha as Emissões na Real Vida
// (decisão 5 de 20/09: só o CEO), seja qual for o payload.
//
// Run: `node tests/js/operationsDirectorDashboard.test.mjs`.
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
export const Link = ({ href, children, ...rest }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

// The stub prints what the real InfoTip would show on hover/tap.
const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel/analisar', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'operations-director-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'operations-director.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/OperationsDirectorDashboard.jsx')],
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
        '@inertiajs/react': inertiaStub,
    },
    plugins: [{
        name: 'infotip-stub',
        setup(b) {
            b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: Dashboard } = await import(pathToFileURL(out).href);

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const { OPERATIONS_DIRECTOR_TABS } = await import(pathToFileURL(out).href);

const render = (reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Dashboard, { role: 'OperationsDirector', reference, resultados }));
};

const tips = (html) => [...html.matchAll(/<span data-infotip="([^"]*)">([\s\S]*?)<\/span>/g)]
    .map((m) => [decode(m[1]), decode(m[2].replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim()]);

// --- Separadores ---------------------------------------------------------------

const EXPECTED_TABS = ["C's", "DE's", "DDJ's", 'Pessoal', 'Leads', 'Cobranças', 'Crédito', 'Produção', 'Análise'];
assert.deepStrictEqual(OPERATIONS_DIRECTOR_TABS.map((t) => t.label), EXPECTED_TABS, 'the nine tabs, in order');

const assertTabs = (tab, html) => {
    for (const { path } of OPERATIONS_DIRECTOR_TABS) {
        assert.ok(html.includes(`/__route__/${path}"`), `${tab}: nav tab to ${path} missing`);
    }
    for (const path of ['dashboard.contracts', 'dashboard.team', 'dashboard.wallets', 'dashboard.payments', 'dashboard.expenses', 'dashboard.total']) {
        assert.ok(!html.includes(`/__route__/${path}"`), `${tab}: must not link to ${path}`);
    }
    for (const label of ['Contratos', 'Equipa', 'Carteiras', 'Pagamentos', 'Despesas', 'Total']) {
        assert.ok(!new RegExp(`>\\s*${label}\\s*<`).test(html), `${tab}: nav tab "${label}" must not exist for this role`);
    }
};

// --- Produção -------------------------------------------------------------------

const producao = (scope) => ({
    production: {
        insurance: { yearly: [1234, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], monthly: Array(30).fill(0) },
        funding: { yearly: [150000, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], monthly: Array(30).fill(0) },
    },
    selected_user_id: null,
    selected_user: null,
    is_anonymized: false,
    scope,
});

const STRUCTURE = { who: 'da tua estrutura (tu e quem está abaixo de ti: 4 pessoas)', subject: 'A tua estrutura' };

const prodNetwork = render('production', producao(null));
assertTabs('Produção (rede)', prodNetwork);
assert.ok(prodNetwork.includes('Toda a empresa'), 'Produção (rede): subtitle says the whole company');
assert.ok(tips(prodNetwork).some(([, t]) => t.includes('de toda a empresa')), 'Produção (rede): ⓘ say the whole company');
assert.ok(!prodNetwork.includes('da tua estrutura'), 'Produção (rede): no structure wording');

const prodOwn = render('production', producao(STRUCTURE));
assertTabs('Produção (estrutura)', prodOwn);
assert.ok(prodOwn.includes('A tua estrutura'), 'Produção (estrutura): subtitle says the structure');
const prodOwnTips = tips(prodOwn);
assert.ok(prodOwnTips.length >= 6, `Produção (estrutura): six ⓘ expected, got ${prodOwnTips.length}`);
for (const [label, text] of prodOwnTips) {
    assert.ok(text.includes('da tua estrutura'), `Produção (estrutura): ⓘ "${label}" still claims another scope: "${text}"`);
    assert.ok(!text.includes('toda a empresa'), `Produção (estrutura): ⓘ "${label}" says "toda a empresa"`);
}

// --- Análise --------------------------------------------------------------------

const analise = (scope, bignumbers = []) => ({
    dash: {
        cancelados: [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0],
        recuperados: Array(12).fill(0),
        labels: ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'],
    },
    weeks: { week: ['1ª Semana', '2ª Semana', '3ª Semana', '4ª Semana'], cancelados: [1, 0, 0, 0], recuperados: [0, 0, 0, 0] },
    bignumbers,
    scope,
});

const anNetwork = render('analyse', analise(null));
assertTabs('Análise (rede)', anNetwork);
assert.ok(tips(anNetwork).filter(([, t]) => t.includes('de toda a empresa')).length >= 4, 'Análise (rede): four ⓘ say the whole company');

const anOwn = render('analyse', analise(STRUCTURE, [{ label: 'Emissões Aceitas', value: '095' }]));
const anOwnTips = tips(anOwn);
assert.ok(anOwnTips.length >= 4, `Análise (estrutura): four ⓘ expected, got ${anOwnTips.length}`);
for (const [label, text] of anOwnTips) {
    assert.ok(!text.includes('toda a empresa'), `Análise (estrutura): ⓘ "${label}" says "toda a empresa"`);
}
assert.ok(anOwnTips.filter(([, t]) => t.includes('da tua estrutura')).length >= 4, 'Análise (estrutura): four ⓘ say the structure');
assert.ok(!/Emissões/.test(anOwn), 'Análise: no «Emissões na Real Vida» block for this role, whatever the payload');

// --- Crédito --------------------------------------------------------------------

const credito = (scope) => ({
    fundings: { total: 1, total_amount: 150000 },
    proposals: { deeded: 0, pending_deed: 0, pending_validation: 0, pending_acceptance: 0, discontinued: 0, refused: 0 },
    stages: {},
    monthly_fundings: { data: Array(12).fill(0), labels: ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'] },
    top_users: [],
    can_open_production: true,
    scope,
});

const crNetwork = render('credit', credito(null));
assertTabs('Crédito (rede)', crNetwork);
assert.ok(crNetwork.includes('Total Financiamentos'), 'Crédito (rede): the panel renders');
assert.ok(!crNetwork.includes('data-credit-scope'), 'Crédito (rede): no scope note on the company-wide panel');

const crOwn = render('credit', credito(STRUCTURE));
assert.ok(crOwn.includes('data-credit-scope'), 'Crédito (estrutura): scope note present');
assert.ok(/Financiamentos e processos da tua estrutura/.test(crOwn), 'Crédito (estrutura): the note names the structure');

// --- Leads: the server's scope_label is shown as is -----------------------------

const leads = {
    funnel: ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'].map((status) => ({ status, title: status, value: '0' })),
    kpis: { total: 1, novas: 1, tratamento: 0, convertidas: 0, perdido: 0, conversion_rate: 0 },
    proposal_funnel: [],
    filters: { interest: '', month: 9, year: 2026, proposal_sector: 'insurances' },
    years: [2026],
    scope_label: 'Tu e a tua equipa (4 pessoas)',
};
const leadsHtml = render('leads', leads);
assertTabs('Leads', leadsHtml);
assert.ok(leadsHtml.includes('Tu e a tua equipa (4 pessoas)'), 'Leads: the scope label reaches the screen');

console.log(`  ok - operationsDirectorDashboard (${OPERATIONS_DIRECTOR_TABS.length} tabs; Produção ${prodOwnTips.length} ⓘ, Análise ${anOwnTips.length} ⓘ follow the scope)`);
