// LF-1375 — the Coordenadora Administrativa's dashboard after the decisions
// of 20/09/2026: every card explains itself, and what was removed stays
// removed.
//
// Renders the REAL tree (Components/Dashboard/AdministrativeCoordinator.jsx)
// for its four tabs — Contratos, Leads, Produção, Análise — and checks that
// every element marked `data-dashboard-card="<name>"` has an InfoTip whose
// aria-label names that card and whose text says over which period it is
// read (the same harness as consultantDashboardTooltips.test.mjs). Then it
// checks the absences: no «Pessoal» tab, no «Cobranças» tab, no «Emissões
// na Real Vida Seguros» block, no «Mediadores» block, no «Equipa».
//
// Run: `node tests/js/administrativeDashboardTooltips.test.mjs`.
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
const dir = mkdtempSync(join(cache, 'administrativa-tooltips-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'administrativa.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/AdministrativeCoordinator.jsx')],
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

const render = (reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Dashboard, { role: 'AdministrativeCoordinator', reference, resultados }));
};

/** [name, ...] of every marked card, and {label -> text} of every tooltip. */
const inventory = (html) => {
    const cards = [...html.matchAll(/data-dashboard-card="([^"]*)"/g)].map((m) => decode(m[1]));
    const tips = [...html.matchAll(/<span data-infotip="([^"]*)">([\s\S]*?)<\/span>/g)]
        .map((m) => [decode(m[1]), decode(m[2].replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim()]);
    return { cards, tips };
};

const assertCovered = (tab, html, floor) => {
    const { cards, tips } = inventory(html);

    for (const name of floor) {
        assert.ok(cards.includes(name), `${tab}: card "${name}" lost its data-dashboard-card marker`);
    }

    for (const name of cards) {
        // EXACT label, not a substring: `label.includes(name)` let the
        // "Recuperados do Mês" tooltip stand in for the "Recuperados" card,
        // so a card whose name is a prefix of another's could lose its ⓘ
        // with the test still green (found in review of LF-1375). These are
        // the two labels InfoTip is given across the dashboards.
        const wanted = [`O que conta em "${name}"`, `Como funciona "${name}"`];
        const match = tips.find(([label]) => wanted.includes(label));
        assert.ok(match, `${tab}: card "${name}" has no tooltip of its own (labels: ${tips.map(([l]) => l).join(' | ')})`);
        const [, text] = match;
        assert.ok(text.length >= 40, `${tab}: tooltip of "${name}" is too short to explain anything: "${text}"`);
        assert.ok(
            /per[íi]odo|m[êe]s|ano|sincronismo|sem limite|Sem período|abre a lista/i.test(text),
            `${tab}: tooltip of "${name}" does not mention its period: "${text}"`,
        );
    }

    return cards.length;
};

// Every tab: the nav row. What the client asked to remove must not be a tab.
const assertTabs = (tab, html) => {
    for (const label of ['Contratos', 'Leads', 'Produção', 'Análise']) {
        assert.ok(html.includes(`>${label}<`) || html.includes(`${label}</`), `${tab}: nav tab "${label}" missing`);
    }
    for (const label of ['Pessoal', 'Cobranças', 'Equipa', 'Pagamentos']) {
        assert.ok(!new RegExp(`>\\s*${label}\\s*<`).test(html), `${tab}: nav tab "${label}" must not exist for this role`);
    }
    assert.ok(!html.includes('/__route__/dashboard.charges'), `${tab}: still links to the Cobranças route`);
    assert.ok(!html.includes('/__route__/dashboard.team'), `${tab}: still links to the Equipa route`);
    assert.ok(!html.includes('/__route__/dashboard.payments'), `${tab}: still links to the Pagamentos route`);
    assert.ok(!html.includes('/__route__/dashboard"'), `${tab}: still links to the Pessoal route`);
};

// --- Contratos (pessoas por cargo) ------------------------------------------

const staff = {
    staff: {
        by_role: [
            { role: 'CEO', label: 'CEO', value: 1 },
            { role: 'AdministrativeCoordinator', label: 'Coordenador(a) Administrativo(a)', value: 1 },
            { role: 'TeamDirector', label: 'Diretor(a) de Equipa', value: 4 },
            { role: 'Consultant', label: 'Consultor(a)', value: 377 },
        ],
        active: 396,
        archived: 1,
    },
};

const contratosHtml = render('contracts', staff);
assertTabs('Contratos', contratosHtml);
const contratos = assertCovered('Contratos', contratosHtml, [
    'Pessoal ativo', 'CEO', 'Coordenador(a) Administrativo(a)', 'Diretor(a) de Equipa', 'Consultor(a)', 'Arquivados',
]);
assert.strictEqual(contratos, 6, 'Contratos: 1 total + 4 job titles + 1 archived');
assert.ok(contratosHtml.includes('>396<'), 'Contratos: the active total is printed');
assert.ok(!/Mediadores/.test(contratosHtml), 'Contratos: no «Mediadores» block (open question for the L&F)');
assert.ok(!/Emissões na Real Vida/.test(contratosHtml), 'Contratos: no «Emissões na Real Vida» block');
assert.ok(!/Contratos Finalizados|Contratos Pendentes/.test(contratosHtml), 'Contratos: no policy counters');
const { tips: contratosTips } = inventory(contratosHtml);
assert.ok(contratosTips.some(([label]) => label === 'Como funciona "Contratos - Por cargo"'), 'Contratos: section has its ⓘ');

// --- Análise ----------------------------------------------------------------

const analise = {
    dash: {
        cancelados: [20, 36, 26, 15, 8, 10, 0, 20, 0, 0, 0, 0],
        recuperados: Array(12).fill(0),
        labels: ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'],
    },
    weeks: { week: ['1ª Semana', '2ª Semana', '3ª Semana', '4ª Semana'], cancelados: [0, 0, 0, 0], recuperados: [0, 0, 0, 0] },
    bignumbers: [],
};

const analiseHtml = render('analyse', analise);
assertTabs('Análise', analiseHtml);
const analiseCards = assertCovered('Análise', analiseHtml, [
    'Cancelados', 'Recuperados', 'Cancelados do Mês', 'Recuperados do Mês',
]);
assert.strictEqual(analiseCards, 4, 'Análise: 2 year charts + 2 month charts');
assert.ok(!/Emissões na Real Vida/.test(analiseHtml), 'Análise: no «Emissões na Real Vida» block');
// Even if the payload carried the trio, the role's tab must not draw it.
const analiseLeak = render('analyse', {
    ...analise,
    bignumbers: [{ label: 'Emissões Aceitas', value: '095' }, { label: 'Emissões Pendentes de Resposta', value: '000' }, { label: 'Emissões Não Aceites', value: '000' }],
});
assert.ok(!/Emissões/.test(analiseLeak), 'Análise: the Emissões block stays hidden for this role whatever the payload');
// The month charts: the ⓘ must say the fourth block runs to the END of the month.
const { tips: analiseTips } = inventory(analiseHtml);
const mesTip = analiseTips.find(([label]) => label.includes('Cancelados do Mês'))?.[1] ?? '';
assert.ok(/22 até ao fim do mês/.test(mesTip), `Análise: month tooltip must describe the 22–end block: "${mesTip}"`);

// --- Produção (toda a empresa, seguros + financiamentos) ----------------------

const producao = {
    production: {
        insurance: { yearly: [7211.4, 1367.4, 5467.54, 5424.39, 5065.69, 4165.28, 4488.69, 12658, 0, 0, 0, 0], monthly: Array(30).fill(0) },
        funding: { yearly: [380000, 0, 283500, 133278.81, 653300, 0, 534110.56, 513999.97, 0, 0, 0, 0], monthly: Array(30).fill(0) },
    },
    selected_user_id: null,
    selected_user: null,
    is_anonymized: false,
};

const year = new Date().getFullYear();
const producaoHtml = render('production', producao, '');
assertTabs('Produção', producaoHtml);
const producaoCards = assertCovered('Produção', producaoHtml, [
    `Total ${year} · Seguros`, `Total ${year} · Financiamentos`,
    'Produção anual · Seguros', 'Produção mensal · Seguros',
    'Produção anual · Financiamentos', 'Produção mensal · Financiamentos',
]);
assert.strictEqual(producaoCards, 6, 'Produção: 2 totals + 2 insurance charts + 2 funding charts');
assert.ok(producaoHtml.includes('Toda a empresa'), 'Produção: the charts say whose production it is');
// pt-PT groups thousands with a no-break space (U+00A0); compare on plain spaces.
const plain = producaoHtml.replace(/[\u00A0\u202F]/g, ' ');
assert.ok(plain.includes('45 848,39 API'), 'Produção: insurance total printed in API');
assert.ok(plain.includes('2 498 189,34 €'), 'Produção: funding total printed in €');
assert.ok(!/Produção Pessoal/.test(producaoHtml), 'Produção: no "Pessoal" wording on a company-wide tab');
assert.ok(!/Individual|Com equipa/.test(producaoHtml), 'Produção: no personal/team scope switch');

// --- Leads (unchanged, still fully covered) ---------------------------------

const leads = {
    funnel: ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'].map((status) => ({
        status, title: status[0].toUpperCase() + status.slice(1), value: '1',
    })),
    kpis: { total: 6, novas: 1, tratamento: 3, convertidas: 1, perdido: 1, conversion_rate: 16.7 },
    proposal_funnel: [
        'Preenchimento de Formulário', 'Aprovados para Apresentação', 'Atenderam a 1º Contacto',
        'Receberam 2º Contacto', 'Participaram na Apresentação', 'Inscreveram-se na L&F',
    ].map((title) => ({ title, value: '0' })),
    filters: { interest: '', month: 9, year: 2026, proposal_sector: 'insurances' },
    years: [2026, 2025],
    scope_label: 'Todas as leads da empresa',
};

const leadsHtml = render('leads', leads);
assertTabs('Leads', leadsHtml);
const leadsCards = assertCovered('Leads', leadsHtml, ['Total de Leads', 'Leads Novas (sem 1º contacto)', 'Novo', 'Inscreveram-se na L&F']);
assert.strictEqual(leadsCards, 16, 'Leads: 4 KPIs + 6 stages + 6 proposal stages');

// --- Cobranças / Equipa: nothing renders for this role ------------------------

for (const reference of ['charges', 'team', 'people']) {
    const html = render(reference, {});
    assert.strictEqual(inventory(html).cards.length, 0, `${reference}: no dashboard cards may render for this role`);
    assert.ok(!/Resumo|Por Prioridade|Carteira pessoal|Equipa/.test(html), `${reference}: no removed panel may render`);
}

console.log(`  ok - administrativeDashboardTooltips (${contratos} Contratos, ${analiseCards} Análise, ${producaoCards} Produção, ${leadsCards} Leads cards covered)`);
