// LF-1391 — every card of the Diretor de Equipa and DDJ dashboards explains
// itself, on all four tabs.
//
// Renders the REAL trees (Components/Dashboard/TeamDirectorDashboard.jsx and
// JuniorDistrictDirectorDashboard.jsx) for Equipa · Pessoal · Leads ·
// Cobranças and checks that every element marked `data-dashboard-card="<name>"`
// has an InfoTip whose aria-label names that card and whose text is a real
// sentence that says over which period / snapshot the figure is read.
//
// Same harness as tests/js/consultantDashboardTooltips.test.mjs (LF-1390) —
// InfoTip is a Radix Popover whose text only exists while open, so it is
// swapped for a stub that prints label + text inline. Cards are found by the
// marker, not by a hand-written list, so a new card without a tooltip fails
// the moment it carries the marker; the lists below are the floor.
//
// Two extra things this file pins, both LF-1391:
//   1. Pessoal, Leads and Cobranças are the consultant's own components, so
//      the two dashboards must render the SAME cards as each other.
//   2. The Cobranças hints must repeat the scope the server sent
//      (`resultados.scope_label`) instead of claiming the consultant's — for a
//      director those numbers are their whole structure's.
//
// Run: `node tests/js/teamDashboardTooltips.test.mjs`.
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

const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel/equipa', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'team-tooltips-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);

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
    return (await import(pathToFileURL(out).href)).default;
};

const TeamDirector = await compile('TeamDirectorDashboard');
const JuniorDistrictDirector = await compile('JuniorDistrictDirectorDashboard');

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const render = (Component, role, reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Component, { role, reference, resultados }));
};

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
        const match = tips.find(([label]) => label.includes(name));
        assert.ok(match, `${tab}: card "${name}" has no tooltip naming it (labels: ${tips.map(([l]) => l).join(' | ')})`);
        const [, text] = match;
        assert.ok(text.length >= 40, `${tab}: tooltip of "${name}" is too short to explain anything: "${text}"`);
        assert.ok(
            /per[íi]odo|m[êe]s|ano|sincronismo|sem limite|Sem período|abre a lista/i.test(text),
            `${tab}: tooltip of "${name}" does not mention its period: "${text}"`,
        );
    }

    return cards;
};

// --- fixtures --------------------------------------------------------------

const personal = {
    api: { current: '1234.56', max: 20000, wallet_unlocked: false },
    funding: { current: 50000, max: 375000 },
    viewer_id: 7,
    policies: { aprovadas: 2, canceladas: 1, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 1, pendentes: 2, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 1, aguardam_registo: 1, aguardam_registo_route: null },
    proposals_funding: { escriturados: 2, descontinuados: 1, cancelados: 1, recusados_rgpd: 1, pendentes: 2 },
    topWorkers: { seguros: [], financiamentos: [], scope_label: 'Diretores de Equipa', ranking_tab: 'de', basis_matters: true },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
};

/** The Equipa payload, with the carousel either flat (a DE) or deep (o DDJ). */
const team = ({ scopeAvailable, scope }) => ({
    policies: { aprovadas: 75, canceladas: 6, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 0, pendentes: 0, refused_status_id: 7 },
    fundings: { efetuadas: 2, agendadas: 1, aguardam_registo: 0, aguardam_registo_route: null },
    proposals_funding: { escriturados: 2, descontinuados: 9, cancelados: 0, recusados_rgpd: 1, pendentes: 5 },
    teamProduction: {
        seguros: [{ name: 'Membro A', value: 1200.5, avatar: null }],
        financiamentos: [],
        idle: { seguros: 1, financiamentos: 2 },
        scope,
        scope_available: scopeAvailable,
        funding_in_progress: 3,
    },
    team: {
        members: [
            { id: 11, name: 'Membro A', photo: null, role: 'Consultor', team_size: scope === 'team' ? 2 : null },
            { id: 12, name: 'Membro B', photo: null, role: 'Consultor', team_size: scope === 'team' ? 0 : null },
        ],
        selected: null,
        scope,
        scope_available: scopeAvailable,
        members_noun: 'consultores',
        scope_ids: scope === 'team' ? [11, 12, 13] : [11, 12],
        roots: [11, 12],
    },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
});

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
    // A director's Leads tab is their structure's, not their own — leads() has
    // always scoped it that way and says so in this very label.
    scope_label: 'Tu e a tua equipa (8 pessoas)',
};

const card = (policies, receipts, amount) => ({ policies, receipts, amount, label: '', synced_at: null, origin: null });
const DIRECTOR_SCOPE = 'das apólices da tua carteira e das da tua equipa (8 pessoas ao todo)';
const charges = {
    cards: {
        in_collection: card(150, 199, 4966.73),
        overdue: card(1, 2, 83.96),
        pending_cancellation: card(0, 0, 0),
        paid: card(69, 70, 3611.83),
        cancelled: card(1, 1, 41.49),
    },
    priorities: { very_high: 0, high: 0, medium: 0, low: 1 },
    last_sync: '2026-09-01T10:00:00+01:00',
    can_sync: false,
    scope_label: DIRECTOR_SCOPE,
};

// --- the two dashboards, tab by tab ----------------------------------------

const ROLES = [
    ['TeamDirector', TeamDirector, { scopeAvailable: false, scope: 'team' }],
    ['JuniorDistrictDirector', JuniorDistrictDirector, { scopeAvailable: true, scope: 'team' }],
];

const perRole = {};

for (const [role, Component, teamShape] of ROLES) {
    // --- Pessoal (both sectors) — the consultant's own tab, unchanged.
    const seguros = assertCovered(`${role} · Pessoal · Seguros`, render(Component, role, 'people', personal), [
        'Carteira pessoal', 'Meta de financiamentos',
        'Ativas', 'Canceladas', 'Recusadas', 'Pendentes', 'Produção · Seguros',
    ]);
    assert.ok(seguros.length >= 7, `${role} · Pessoal · Seguros: expected at least 7 cards, found ${seguros.length}`);

    const financiamentos = assertCovered(`${role} · Pessoal · Financiamentos`, render(Component, role, 'people', personal, '?sector=fundings'), [
        'Carteira pessoal', 'Meta de financiamentos',
        'Efetuadas', 'Por registar', 'Agendadas',
        'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes',
        'Produção · Financiamentos',
    ]);
    assert.ok(financiamentos.length >= 11, `${role} · Pessoal · Financiamentos: expected at least 11 cards, found ${financiamentos.length}`);

    // --- Equipa (both sectors). The two production charts are the cards this
    //     tab used to carry without a tooltip (LF-1391).
    const equipaSeguros = assertCovered(`${role} · Equipa · Seguros`, render(Component, role, 'team', team(teamShape)), [
        'Ativas', 'Canceladas', 'Recusadas', 'Pendentes', 'Produção · Seguros',
    ]);
    const equipaFundings = assertCovered(`${role} · Equipa · Financiamentos`, render(Component, role, 'team', team(teamShape), '?sector=fundings'), [
        'Efetuadas', 'Por registar', 'Agendadas',
        'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes',
        'Produção · Financiamentos',
    ]);

    // The Equipa tab never shows the viewer's own targets — those are Pessoal's.
    for (const name of ['Carteira pessoal', 'Meta de financiamentos']) {
        assert.ok(!equipaSeguros.includes(name), `${role} · Equipa: "${name}" belongs to the Pessoal tab`);
        assert.ok(!equipaFundings.includes(name), `${role} · Equipa: "${name}" belongs to the Pessoal tab`);
    }

    // LF-100264 — the Individual/Com equipa switch must not promise that its
    // choice reaches the lists opened from "Mais >>" when it does not. For a
    // DE with depth the destination narrows by getTeamMembers() (direct
    // reports), so the list is shorter than the card: the tab has to say so,
    // on the page and not only on hover.
    const limitedTeam = team(teamShape);
    limitedTeam.team.drilldown_limited = true;
    const limitedHtml = render(Component, role, 'team', limitedTeam);
    assert.ok(
        limitedHtml.includes('mostram apenas os teus') && limitedHtml.includes('Mais'),
        `${role} · Equipa: the short drill-through must be announced on the page, not only in a tooltip`,
    );
    assert.ok(
        !limitedHtml.includes('aplica-se a todos os indicadores desta página e às'),
        `${role} · Equipa: the switch still promises that the choice reaches the "Mais >>" lists`,
    );

    // ...and stays quiet when card and list do agree (o DDJ, and a DE with a
    // flat team), or the warning would be the new lie.
    const matchingTeam = team(teamShape);
    matchingTeam.team.drilldown_limited = false;
    const matchingHtml = render(Component, role, 'team', matchingTeam);
    assert.ok(
        !matchingHtml.includes('mostram apenas os teus'),
        `${role} · Equipa: warns about a short drill-through that does not happen`,
    );

    // An empty Equipa (3 of the 4 Diretores de Equipa on dev have nobody
    // linked) must say so and must not throw.
    const emptyTeam = team(teamShape);
    emptyTeam.team.members = [];
    emptyTeam.team.scope_ids = [];
    emptyTeam.team.roots = [];
    emptyTeam.team.scope_available = false;
    emptyTeam.teamProduction.scope_available = false;
    emptyTeam.teamProduction.seguros = [];
    const emptyHtml = render(Component, role, 'team', emptyTeam);
    assert.ok(
        emptyHtml.includes('Ainda não há ninguém para analisar aqui'),
        `${role} · Equipa vazia: the carousel must explain the empty state`,
    );
    assertCovered(`${role} · Equipa vazia`, emptyHtml, ['Ativas', 'Canceladas']);

    // --- Leads (both proposal sectors).
    for (const proposal_sector of ['insurances', 'fundings']) {
        const html = render(Component, role, 'leads', { ...leads, filters: { ...leads.filters, proposal_sector } });
        const n = assertCovered(`${role} · Leads · ${proposal_sector}`, html, [
            'Total de Leads', 'Leads Novas (sem 1º contacto)', 'Leads em Tratamento', 'Leads Convertidas',
            'Novo', 'Contactado', 'Qualificado', 'Proposta', 'Ganho', 'Perdido',
            'Preenchimento de Formulário', 'Inscreveram-se na L&F',
        ]);
        assert.strictEqual(n.length, 16, `${role} · Leads · ${proposal_sector}: 4 KPIs + 6 stages + 6 proposal stages`);
        // The Leads tab of a director is the structure's; the tab has always
        // said so and must keep saying so.
        assert.ok(html.includes('Tu e a tua equipa'), `${role} · Leads: the scope label must be on screen`);
    }

    // --- Cobranças.
    const chargesHtml = render(Component, role, 'charges', charges);
    const cobrancas = assertCovered(`${role} · Cobranças`, chargesHtml, [
        'Resumo · Em cobrança', 'Resumo · Atraso de Pagamento', 'Resumo · Processo de Anulação', 'Resumo · Cobrados', 'Resumo · Anulados',
        'Prioridade Muito Alta', 'Prioridade Alta', 'Prioridade Média', 'Prioridade Baixa',
        'Etapa · Em cobrança', 'Etapa · Atraso de Pagamento', 'Etapa · Aviso de Anulação', 'Etapa · Apólice Cancelada', 'Etapa · Cobrados',
        'Concluídas · Em atraso', 'Concluídas · Canceladas',
    ]);
    assert.strictEqual(cobrancas.length, 16, '5 summary + 4 priority + 5 stage + 2 concluded cards');

    // LF-1391: the scope the server sent, not the consultant's.
    const { tips: chargeTips } = inventory(chargesHtml);
    const scoped = chargeTips.filter(([, text]) => text.includes(DIRECTOR_SCOPE));
    assert.ok(
        scoped.length >= 14,
        `${role} · Cobranças: only ${scoped.length} tooltips repeat the scope the server sent`,
    );
    for (const [label, text] of chargeTips) {
        assert.ok(
            !text.includes('só das apólices de que és consultor'),
            `${role} · Cobranças: "${label}" still claims the consultant's scope on a director's screen`,
        );
    }
    assert.ok(
        chargesHtml.includes('números das apólices da tua carteira'),
        `${role} · Cobranças: the scope must be on screen, not only inside a ⓘ`,
    );

    for (const section of ['Resumo', 'Por Prioridade', 'Por Etapa', 'Concluídas ou em Fase de Conclusão']) {
        assert.ok(chargeTips.some(([label]) => label === `Como funciona "${section}"`), `${role} · Cobranças: section "${section}" has no ⓘ`);
    }

    perRole[role] = {
        pessoal: [...seguros, ...financiamentos].sort(),
        equipa: [...equipaSeguros, ...equipaFundings].sort(),
        cobrancas: cobrancas.sort(),
    };
}

// The DE's and o DDJ's tabs are the same components fed the same payload —
// they must offer the same cards. A difference here means one of the two
// dashboards drifted (LF-1391: "Pessoal = o dashboard do consultor").
for (const tab of ['pessoal', 'equipa', 'cobrancas']) {
    assert.deepStrictEqual(
        perRole.TeamDirector[tab],
        perRole.JuniorDistrictDirector[tab],
        `The DE and o DDJ show different cards on ${tab}`,
    );
}

// And the consultant's own Cobranças keeps the consultant wording when the
// server sends the consultant's scope.
const consultantCharges = render(TeamDirector, 'TeamDirector', 'charges', {
    ...charges,
    scope_label: 'só das apólices de que és consultor',
});
const { tips: consultantTips } = inventory(consultantCharges);
assert.ok(
    consultantTips.some(([, text]) => text.includes('só das apólices de que és consultor')),
    'Cobranças: the consultant scope must still be worded as before',
);
assert.ok(
    !consultantCharges.includes('· números só das apólices'),
    'Cobranças: the on-screen scope line is noise when there is only one possible scope',
);

console.log(
    `  ok - teamDashboardTooltips (DE + DDJ · ${perRole.TeamDirector.pessoal.length} Pessoal, ` +
    `${perRole.TeamDirector.equipa.length} Equipa, 16 Leads ×2, ${perRole.TeamDirector.cobrancas.length} Cobranças cards covered)`
);
