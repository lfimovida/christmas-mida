// LF-1374 — every card of the Coordenador Nacional's dashboard explains
// itself, and says WHOSE numbers it shows.
//
// Renders the REAL tree (Components/Dashboard/NationalCoordinatorDashboard.jsx)
// for the four tabs — C's / DE's / DDJ's (both sectors) and Pessoal — and
// checks that every element marked `data-dashboard-card="<name>"` has an
// InfoTip whose aria-label names that card and whose text is a real sentence
// naming its period. On the network tabs the text must also say the number is
// the whole of L&F's ("de todos os consultores da L&F"), never "da equipa" —
// the claim a branch dashboard makes. Same harness as
// consultantDashboardTooltips.test.mjs.
//
// Run: `node tests/js/nationalCoordinatorDashboardTooltips.test.mjs`.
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
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel/cs' } };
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
globalThis.window = { location: { search: '', pathname: '/painel/cs', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'nc-tooltips-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'nc.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/NationalCoordinatorDashboard.jsx')],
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
    return renderToStaticMarkup(React.createElement(Dashboard, { role: 'NationalCoordinator', reference, resultados }));
};

const inventory = (html) => {
    const cards = [...html.matchAll(/data-dashboard-card="([^"]*)"/g)].map((m) => decode(m[1]));
    const tips = [...html.matchAll(/<span data-infotip="([^"]*)">([\s\S]*?)<\/span>/g)]
        .map((m) => [decode(m[1]), decode(m[2].replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim()]);
    return { cards, tips };
};

const assertCovered = (tab, html, floor, { mustSay = null, mustNotSay = null } = {}) => {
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
        if (mustSay) {
            assert.ok(text.includes(mustSay), `${tab}: tooltip of "${name}" does not say whose it is ("${mustSay}"): "${text}"`);
        }
        if (mustNotSay) {
            assert.ok(!text.includes(mustNotSay), `${tab}: tooltip of "${name}" still says "${mustNotSay}": "${text}"`);
        }
    }

    return cards.length;
};

// --- Network tabs -----------------------------------------------------------

const member = (id, name, role) => ({ id, name, photo: null, role, team_size: null });

const networkPayload = (members, noun) => ({
    policies: { aprovadas: 3, canceladas: 1, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 0, pendentes: 0, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 1, aguardam_registo: 1, aguardam_registo_route: null },
    proposals_funding: { escriturados: 2, descontinuados: 1, cancelados: 0, recusados_rgpd: 0, pendentes: 1 },
    teamProduction: {
        seguros: members.length ? [{ name: members[0].name, value: 300, avatar: null }] : [],
        financiamentos: [],
        idle: { seguros: Math.max(0, members.length - 1), financiamentos: members.length },
        scope: 'personal',
        scope_available: false,
        funding_in_progress: 1,
    },
    team: {
        members,
        selected: null,
        scope: 'personal',
        scope_available: false,
        network: true,
        members_noun: noun,
        scope_ids: members.map((m) => m.id),
        roots: members.map((m) => m.id),
    },
    production: {
        insurance: { yearly: Array(12).fill(0), monthly: [] },
        funding: { yearly: Array(12).fill(0), monthly: [] },
        yearly: Array(12).fill(0), monthly: [],
    },
});

const INSURANCE_FLOOR = ['Ativas', 'Canceladas', 'Recusadas', 'Pendentes', 'Produção · Seguros', 'Produção por consultor'];
const FUNDING_FLOOR = [
    'Efetuadas', 'Por registar', 'Agendadas',
    'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes',
    'Produção · Financiamentos', 'Produção por consultor',
];

const consultants = [member(1, 'Consultor Um', 'Consultor'), member(2, 'Consultora Dois', 'Consultor'), member(3, 'Consultor Três', 'Consultor')];
const cs = networkPayload(consultants, 'consultores');

const csSeguros = render('cs', cs);
const n1 = assertCovered("C's · Seguros", csSeguros, INSURANCE_FLOOR, { mustSay: 'de todos os consultores da L&F', mustNotSay: 'da equipa' });
assert.ok(n1 >= 6, `C's · Seguros: expected at least 6 cards, found ${n1}`);
assert.ok(csSeguros.includes('Rede L&amp;F'), "C's: the rail is headed «Rede L&F», not «Equipa»");
assert.ok(csSeguros.includes('Todos os consultores da L&amp;F (3)'), "C's: the rail says how many consultants the network has");
assert.ok(csSeguros.includes('Todos os consultores da L&amp;F'), "C's: the chart subtitle names the whole network");

const n2 = assertCovered("C's · Financiamentos", render('cs', cs, '?sector=fundings'), FUNDING_FLOOR, { mustSay: 'de todos os consultores da L&F', mustNotSay: 'da equipa' });
assert.ok(n2 >= 10, `C's · Financiamentos: expected at least 10 cards, found ${n2}`);

// DE's and DDJ's: same tree, other nouns.
const des = networkPayload([member(4, 'Diretora de Equipa', 'Diretor de Equipa')], 'diretores de equipa');
assertCovered("DE's · Seguros", render('des', des), ['Ativas', 'Canceladas', 'Produção · Seguros', 'Produção por diretor de equipa'], { mustSay: 'de todos os diretores de equipa da L&F' });
const ddjs = networkPayload([member(5, 'Diretor Distrital', 'Diretor Distrital Júnior')], 'diretores distritais júnior');
assertCovered("DDJ's · Financiamentos", render('ddjs', ddjs, '?sector=fundings'), ['Efetuadas', 'Escriturados', 'Produção · Financiamentos'], { mustSay: 'de todos os diretores distritais júnior da L&F' });

// Picking someone: the hints follow the person, not the network.
const picked = { ...cs, team: { ...cs.team, selected: 2, scope_ids: [2], roots: [2] } };
assertCovered("C's · Consultora Dois", render('cs', picked), ['Ativas', 'Produção · Seguros'], { mustSay: 'de Consultora Dois', mustNotSay: 'da L&F' });

// A branch dashboard (network: false) keeps saying "da equipa" — the
// Coordinator's and the directors' tabs did not change their claim.
const branch = { ...cs, team: { ...cs.team, network: false } };
const branchHtml = render('cs', branch);
assertCovered("Branch · Seguros", branchHtml, ['Ativas', 'Produção · Seguros'], { mustSay: 'da equipa', mustNotSay: 'da L&F' });
assert.ok(!branchHtml.includes('Rede L&amp;F'), 'Branch: the rail is still headed «Equipa»');

// An empty network says so in its own words.
const empty = networkPayload([], 'diretores distritais júnior');
assert.ok(render('ddjs', empty).includes('Ainda não há ninguém com este papel na L&amp;F.'), "DDJ's: empty network message");

// --- Pessoal ---------------------------------------------------------------

const personal = {
    api: { current: '1000.00', max: 20000, wallet_unlocked: false },
    funding: { current: 50000, max: 375000 },
    viewer_id: 7,
    policies: { aprovadas: 1, canceladas: 0, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 0, pendentes: 0, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 0, aguardam_registo: 0, aguardam_registo_route: null },
    proposals_funding: { escriturados: 0, descontinuados: 0, cancelados: 0, recusados_rgpd: 0, pendentes: 0 },
    topWorkers: { seguros: [], financiamentos: [], scope_label: 'Toda a rede comercial', ranking_tab: 'consultores', basis_matters: true },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
};

const p1 = assertCovered('Pessoal · Seguros', render('people', personal), [
    'Carteira pessoal', 'Meta de financiamentos', 'Ativas', 'Canceladas', 'Recusadas', 'Pendentes', 'Produção · Seguros',
]);
assert.ok(p1 >= 7, `Pessoal · Seguros: expected at least 7 cards, found ${p1}`);
const p2 = assertCovered('Pessoal · Financiamentos', render('people', personal, '?sector=fundings'), [
    'Carteira pessoal', 'Meta de financiamentos', 'Efetuadas', 'Por registar', 'Agendadas',
    'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes', 'Produção · Financiamentos',
]);
assert.ok(p2 >= 11, `Pessoal · Financiamentos: expected at least 11 cards, found ${p2}`);

console.log(`  ok - nationalCoordinatorDashboardTooltips (${n1} + ${n2} network cards, ${p1} + ${p2} Pessoal cards covered)`);
