// LF-1391 — the Individual / Com equipa switch writes BOTH of its positions
// into the query string.
//
// The backend default is now a role decision (defaultTeamScope): the Equipa
// tab opens in "Com equipa" for a Diretor de Equipa and for o DDJ, and in
// "Individual" for everyone else. The frontend half of that fix is that
// turning the switch OFF writes `team_scope=personal` instead of deleting the
// parameter — delete it and the role default takes over again on the very next
// reload, so the choice a director just made is silently undone.
//
// Restoring `params.delete('team_scope')` leaves every other test in the repo
// green, which is exactly why this file exists.
//
// Method: the switch is handed down Team.jsx -> TeamMemberCarousel ->
// SegmentedToggle as `onScopeChange`, and static markup has no handlers to
// click. So TeamMemberCarousel is swapped for a stub that hands the callback
// back out, and the Inertia router is swapped for one that records what it was
// asked to navigate to — the same stubbing style as the tooltip tests.
//
// Run: `node tests/js/teamDashboardScopeSwitch.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// router.get records instead of navigating: [pathname, params].
const INERTIA_STUB = `
import React from 'react';
globalThis.__visits = [];
export const router = {
    post() {},
    visit() {},
    reload() {},
    get(url, params) { globalThis.__visits.push([url, params]); },
    page: { url: '/painel/equipa' },
};
export const usePage = () => ({ props: { objectiveShortcuts: [] } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;

// Hands the switch's callback back out so the test can throw it, which is the
// one thing renderToStaticMarkup cannot do.
const CAROUSEL_STUB = `
import React from 'react';
export default function TeamMemberCarousel({ onScopeChange, scope, scopeAvailable }) {
    globalThis.__onScopeChange = onScopeChange;
    globalThis.__carousel = { scope, scopeAvailable };
    return React.createElement('div', { 'data-carousel': scope ?? '' });
}
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel/equipa', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'team-scope-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
const carouselStub = join(dir, 'carousel-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
writeFileSync(carouselStub, CAROUSEL_STUB);

const out = join(dir, 'team.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/Team.jsx')],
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
        name: 'stubs',
        setup(b) {
            b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub }));
            b.onResolve({ filter: /(^|\/)TeamMemberCarousel(\.jsx)?$/ }, () => ({ path: carouselStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: TeamDashboard } = await import(pathToFileURL(out).href);

const payload = (scope) => ({
    policies: { aprovadas: 1, canceladas: 0, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 0, pendentes: 0, refused_status_id: 7 },
    fundings: { efetuadas: 0, agendadas: 0, aguardam_registo: 0, aguardam_registo_route: null },
    proposals_funding: { escriturados: 0, descontinuados: 0, cancelados: 0, recusados_rgpd: 0, pendentes: 0 },
    teamProduction: {
        seguros: [], financiamentos: [],
        idle: { seguros: 0, financiamentos: 0 },
        scope, scope_available: true, funding_in_progress: 0,
    },
    team: {
        members: [{ id: 11, name: 'Membro A', photo: null, role: 'Consultor', team_size: scope === 'team' ? 1 : null }],
        selected: null,
        scope,
        scope_available: true,
        members_noun: 'consultores',
        scope_ids: scope === 'team' ? [11, 12] : [11],
        roots: [11],
    },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
});

/** Render the tab with this query string, then move the switch to `to`. */
const flip = (search, scope, to) => {
    globalThis.window.location.search = search;
    globalThis.__visits = [];
    globalThis.__onScopeChange = null;
    renderToStaticMarkup(React.createElement(TeamDashboard, { resultados: payload(scope) }));

    assert.ok(
        typeof globalThis.__onScopeChange === 'function',
        'Team.jsx no longer hands a scope callback to the carousel — the switch cannot be driven',
    );
    globalThis.__onScopeChange(to);

    assert.strictEqual(globalThis.__visits.length, 1, `moving the switch to "${to}" did not reload the page once`);
    const [url, params] = globalThis.__visits[0];
    return { url, params };
};

// --- The whole point: OFF is written down, not erased. --------------------

const off = flip('', 'team', 'personal');
assert.strictEqual(
    off.params.team_scope,
    'personal',
    'Turning the switch to "Individual" must write team_scope=personal. Deleting the parameter '
    + 'hands the decision back to defaultTeamScope(), which answers "team" for a DE and for o DDJ — '
    + 'so the choice is undone on the next reload and the switch looks broken.',
);
assert.ok(
    'team_scope' in off.params,
    'team_scope must be present in the query string, not dropped',
);

const on = flip('?team_scope=personal', 'personal', 'team');
assert.strictEqual(on.params.team_scope, 'team', 'Turning the switch to "Com equipa" must write team_scope=team');

// Both positions stay on the page we are on — this component backs four tabs.
for (const { url } of [off, on]) {
    assert.strictEqual(url, '/painel/equipa', 'the switch must reload the tab it is on, not a hard-coded route');
}

// --- What the switch must NOT touch ---------------------------------------

// Changing WHO is counted does not change WHEN, so a block left on its own
// period keeps it — unlike the month/"Desde sempre" control above it.
const withDates = flip(
    '?team_policies_start_date=2026-01-01&team_policies_end_date=2026-01-31&team_member=11&period=all',
    'team',
    'personal',
);
assert.strictEqual(withDates.params.team_policies_start_date, '2026-01-01', 'the switch cleared a block date range');
assert.strictEqual(withDates.params.team_policies_end_date, '2026-01-31', 'the switch cleared a block date range');
assert.strictEqual(withDates.params.team_member, '11', 'the switch dropped the selected member');
assert.strictEqual(withDates.params.period, 'all', 'the switch dropped the page period');
assert.strictEqual(withDates.params.team_scope, 'personal');

// A second flip in the same direction is idempotent, not additive.
const again = flip('?team_scope=personal', 'personal', 'personal');
assert.strictEqual(again.params.team_scope, 'personal');

console.log('  ok - teamDashboardScopeSwitch (both positions written; member, period and block ranges preserved)');
