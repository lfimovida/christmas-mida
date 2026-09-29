// LF-1390 — every card of the consultant dashboard explains itself.
//
// Renders the REAL consultant tree (Components/Dashboard/Consultant.jsx) for
// the three tabs — Pessoal (both sectors), Leads and Cobranças — and checks
// that every element marked `data-dashboard-card="<name>"` has an InfoTip
// whose aria-label names that card and whose text is a real sentence.
//
// InfoTip is a Radix Popover, so its text only exists in the DOM while open;
// here it is swapped for a stub that prints label + text inline, which is
// what lets the coverage be asserted from static markup. Cards are found by
// the marker, not by a hand-written list, so a new card without a tooltip
// fails the moment it carries the marker; the lists below are the floor —
// they fail if a known card loses its marker.
//
// Run: `node tests/js/consultantDashboardTooltips.test.mjs`.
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
// Personal.jsx and sectorLayout read the query string at render time.
globalThis.window = { location: { search: '', pathname: '/painel', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'consultant-tooltips-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'consultant.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/Consultant.jsx')],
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
    // DateRangePicker imports react-date-range's stylesheets.
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: Consultant } = await import(pathToFileURL(out).href);

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const render = (reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Consultant, { role: 'Consultant', reference, resultados }));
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
        // A dashboard hint has to say over which period / snapshot the number
        // is read — the exact question the client asked (LF-1390).
        assert.ok(
            /per[íi]odo|m[êe]s|ano|sincronismo|sem limite|Sem período|abre a lista/i.test(text),
            `${tab}: tooltip of "${name}" does not mention its period: "${text}"`,
        );
    }

    return cards.length;
};

// --- Pessoal ---------------------------------------------------------------

const personal = {
    api: { current: '1234.56', max: 20000, wallet_unlocked: false },
    funding: { current: 50000, max: 375000, from: '2024-03-05' },
    viewer_id: 7,
    policies: { aprovadas: 2, canceladas: 1, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 1, pendentes: 2, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 1, aguardam_registo: 1, aguardam_registo_route: null },
    proposals_funding: { escriturados: 2, descontinuados: 1, cancelados: 1, recusados_rgpd: 1, pendentes: 2 },
    topWorkers: { seguros: [], financiamentos: [], scope_label: 'Consultores', ranking_tab: 'consultores', basis_matters: false },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
};

const seguros = assertCovered('Pessoal · Seguros', render('people', personal), [
    'Carteira pessoal', 'Meta de financiamentos',
    'Ativas', 'Canceladas', 'Recusadas', 'Pendentes', 'Produção · Seguros',
]);
assert.ok(seguros >= 7, `Pessoal · Seguros: expected at least 7 cards, found ${seguros}`);

const financiamentos = assertCovered('Pessoal · Financiamentos', render('people', personal, '?sector=fundings'), [
    'Carteira pessoal', 'Meta de financiamentos',
    'Efetuadas', 'Por registar', 'Agendadas',
    'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes',
    'Produção · Financiamentos',
]);
assert.ok(financiamentos >= 11, `Pessoal · Financiamentos: expected at least 11 cards, found ${financiamentos}`);

// The wallet caption changes once unlocked / the target is met — the ⓘ must
// survive both states.
const unlocked = render('people', {
    ...personal,
    api: { current: '42000', max: 20000, wallet_unlocked: true },
    funding: { current: 400000, max: 375000 },
});
assertCovered('Pessoal · desbloqueada', unlocked, ['Carteira pessoal', 'Meta de financiamentos']);
assert.ok(unlocked.includes('Meta da L&amp;F de financiamentos dos últimos 12 meses atingida'), 'reached-target caption names the 12-month window');

// LF-1390 (André, 21/09/2026): the target is measured over 12 rolling months,
// not the calendar year. The ⓘ names the first day of the window the server
// sends, and neither the caption nor the ⓘ may still say "ano civil"/"anual".
{
    const tipOf = (html) => inventory(html).tips.find(([label]) => label === 'O que conta em "Meta de financiamentos"')[1];
    const tip = tipOf(render('people', personal));
    assert.ok(tip.includes('12 meses móveis, desde 5 de março de 2024'), `funding ⓘ names the window start: "${tip}"`);
    assert.ok(!/ano civil|anual/i.test(tip), `funding ⓘ still speaks of the calendar year: "${tip}"`);
    const pending = render('people', personal);
    assert.ok(pending.includes('meta da L&amp;F de financiamentos dos últimos 12 meses'), 'pending caption names the 12-month window');
    assert.ok(!/meta anual/i.test(pending) && !/meta anual/i.test(unlocked), 'no caption says "meta anual"');
    // `from` is a bare date: read as UTC midnight (new Date('2024-03-05')) it
    // shows the day before anywhere west of Greenwich. Node re-reads TZ on
    // assignment, so render once in a negative-offset zone.
    const tz = process.env.TZ;
    process.env.TZ = 'America/Sao_Paulo';
    try {
        const west = tipOf(render('people', personal));
        assert.ok(west.includes('desde 5 de março de 2024'), `funding ⓘ shifts the date west of UTC: "${west}"`);
    } finally {
        if (tz === undefined) delete process.env.TZ; else process.env.TZ = tz;
    }
    // Without the date (older payload) the ⓘ still reads, just without it.
    const bare = tipOf(render('people', { ...personal, funding: { current: 50000, max: 375000 } }));
    assert.ok(bare.includes('(12 meses móveis)') && !bare.includes('desde'), `funding ⓘ without a date: "${bare}"`);
}

// --- Leads -----------------------------------------------------------------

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
    scope_label: 'Apenas as tuas leads',
};

for (const proposal_sector of ['insurances', 'fundings']) {
    const html = render('leads', { ...leads, filters: { ...leads.filters, proposal_sector } });
    const n = assertCovered(`Leads · ${proposal_sector}`, html, [
        'Total de Leads', 'Leads Novas (sem 1º contacto)', 'Leads em Tratamento', 'Leads Convertidas',
        'Novo', 'Contactado', 'Qualificado', 'Proposta', 'Ganho', 'Perdido',
        'Preenchimento de Formulário', 'Inscreveram-se na L&F',
    ]);
    assert.strictEqual(n, 16, `Leads · ${proposal_sector}: 4 KPIs + 6 stages + 6 proposal stages`);
}

// --- Cobranças -------------------------------------------------------------

const card = (policies, receipts, amount) => ({ policies, receipts, amount, label: '', synced_at: null, origin: null });
const charges = {
    cards: {
        in_collection: card(70, 98, 4966.73),
        overdue: card(1, 2, 83.96),
        pending_cancellation: card(0, 0, 0),
        paid: card(69, 70, 3611.83),
        cancelled: card(1, 1, 41.49),
    },
    priorities: { very_high: 0, high: 0, medium: 0, low: 1 },
    last_sync: '2026-09-01T10:00:00+01:00',
    can_sync: false,
};

const cobrancas = assertCovered('Cobranças', render('charges', charges), [
    'Resumo · Em cobrança', 'Resumo · Atraso de Pagamento', 'Resumo · Processo de Anulação', 'Resumo · Cobrados', 'Resumo · Anulados',
    'Prioridade Muito Alta', 'Prioridade Alta', 'Prioridade Média', 'Prioridade Baixa',
    'Etapa · Em cobrança', 'Etapa · Atraso de Pagamento', 'Etapa · Aviso de Anulação', 'Etapa · Apólice Cancelada', 'Etapa · Cobrados',
    'Concluídas · Em atraso', 'Concluídas · Canceladas',
]);
assert.strictEqual(cobrancas, 16, '5 summary + 4 priority + 5 stage + 2 concluded cards');

// The section titles carry their own ⓘ too.
const { tips: chargeTips } = inventory(render('charges', charges));
for (const section of ['Resumo', 'Por Prioridade', 'Por Etapa', 'Concluídas ou em Fase de Conclusão']) {
    assert.ok(chargeTips.some(([label]) => label === `Como funciona "${section}"`), `Cobranças: section "${section}" has no ⓘ`);
}

console.log(`  ok - consultantDashboardTooltips (${seguros} + ${financiamentos} Pessoal, 16 Leads, ${cobrancas} Cobranças cards covered)`);
