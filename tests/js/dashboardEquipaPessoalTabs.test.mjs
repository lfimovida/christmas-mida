// LF-100305 — os separadores «Equipa» e «Pessoal» do painel levam cada um ao
// seu âmbito, e cada um abre o seu corpo.
//
// Substitui teamDashboardScopeSwitch.test.mjs. Esse teste conduzia o
// interruptor «Individual / Com equipa» dentro do separador Equipa, que o
// PR #367 retirou de propósito (decisão do André, 23/09: as tabs e o
// interruptor eram redundantes). O âmbito passou a ser escolhido pelo
// SEPARADOR: «Equipa» → route('dashboard.team') → DashboardController::team(),
// sempre a estrutura; «Pessoal» → route('dashboard') → index(), só o próprio.
//
// Metade dados (o que cada rota devolve) já está fixada em PHP, com valores
// distintos nos dois lados: tests/Feature/TeamDashboardNumbersTest.php,
// test_pessoal_counts_only_the_viewers_own_production (300 € do próprio, sem os
// 1000 + 2000 da estrutura) e test_equipa_of_a_ddj_covers_the_whole_subtree_by_
// default (500 + 700 da estrutura, sem os 900 do próprio).
//
// Este ficheiro fixa a metade do ecrã, que nenhum teste PHP vê: em cada painel
// que tem os dois separadores,
//   1. o botão com o rótulo «Equipa» aponta para dashboard.team E o botão
//      «Pessoal» aponta para dashboard — os dois, porque um teste que só
//      olhasse para um passava com os caminhos trocados;
//   2. reference='team' abre o corpo da Equipa e marca «Equipa» como ativo;
//      reference='people' abre o corpo Pessoal e marca «Pessoal» como ativo.
//
// Método: a página real Pages/Dashboard/Index.jsx empacotada com o esbuild;
// Personal.jsx e Team.jsx trocados por stubs que só dizem quem são (os seus
// números já são testados noutros ficheiros), Link trocado por um <a href>.
//
// Correr: `node tests/js/dashboardEquipaPessoalTabs.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel' } };
export const usePage = () => ({ props: { auth: { user: { name: 'Ana Matos', roles: [] } }, objectiveShortcuts: [] } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

// Cada corpo diz quem é e devolve o marcador que recebeu, para se ver que o
// payload do servidor chega ao corpo aberto.
const bodyStub = (tab) => `
import React from 'react';
export default function Body({ resultados }) {
    return React.createElement('section', { 'data-tab-body': '${tab}' }, resultados?.marker ?? '');
}
`;

const LAYOUT_STUB = `
import React from 'react';
export default function Layout({ children }) { return React.createElement('main', null, children); }
`;
const NULL_STUB = `export default function Nothing() { return null; }`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const dir = bundleDir('equipa-pessoal-');
const stubs = {
    inertia: INERTIA_STUB,
    personal: bodyStub('pessoal'),
    team: bodyStub('equipa'),
    layout: LAYOUT_STUB,
    nothing: NULL_STUB,
};
const stubPath = {};
for (const [name, src] of Object.entries(stubs)) {
    stubPath[name] = join(dir, `${name}-stub.js`);
    writeFileSync(stubPath[name], src);
}

const out = join(dir, 'dashboard.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Dashboard/Index.jsx')],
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
        '@inertiajs/react': stubPath.inertia,
    },
    plugins: [{
        name: 'stubs',
        setup(b) {
            // A página e os três painéis são reais; tudo o resto que importam
            // (outros painéis, outros separadores, layout) é um stub vazio —
            // só interessa quem é aberto e para onde apontam os botões.
            const REAL_FROM_PAGE = /\/(CEODashboard|TeamDirectorDashboard|JuniorDistrictDirectorDashboard)(\.jsx)?$/;
            // Reais também: os botões (o de Cobranças é um NavButton com a guarda
            // do LF-1376) e o useFeatures, de que o CEO lê a flag experimental
            // (LF-1376) — um stub vazio não exporta o hook e o bundle não fecha.
            const REAL_FROM_PANEL = /\/(NavButton|ChargesNavButton|Hooks\/useFeatures)(\.jsx?)?$/;
            b.onResolve({ filter: /.*/ }, (args) => {
                const from = args.importer.replace(/\\/g, '/');
                if (/\/Components\/Dashboard\/Personal(\.jsx)?$/.test(args.path)) return { path: stubPath.personal };
                if (/\/Components\/Dashboard\/Team(\.jsx)?$/.test(args.path)) return { path: stubPath.team };
                if (from.endsWith('/Pages/Dashboard/Index.jsx') && args.path.startsWith('@/')) {
                    if (/\/DashboardLayout$/.test(args.path)) return { path: stubPath.layout };
                    return REAL_FROM_PAGE.test(args.path) ? undefined : { path: stubPath.nothing };
                }
                if (REAL_FROM_PAGE.test(from.replace(/\.jsx$/, '')) && args.path.startsWith('@/')) {
                    return REAL_FROM_PANEL.test(args.path) ? undefined : { path: stubPath.nothing };
                }
                return undefined;
            });
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: Dashboard } = await import(pathToFileURL(out).href);

const render = (role, reference) => renderToStaticMarkup(React.createElement(Dashboard, {
    auth: { user: { name: 'Ana Matos', roles: [] } },
    role,
    reference,
    resultados: { marker: `payload-${reference}` },
}));

/** { rótulo: { href, active } } de cada botão de separador. */
const tabs = (html) => {
    const found = {};
    for (const m of html.matchAll(/<a href="([^"]+)"><div class="([^"]*)">([^<]+)<\/div><\/a>/g)) {
        found[m[3].trim()] = { href: m[1], active: /\bbg-white\b/.test(m[2]) };
    }
    return found;
};

const bodies = (html) => [...html.matchAll(/data-tab-body="([^"]+)"/g)].map((m) => m[1]);

// Os três painéis com os dois separadores (CEO, Diretor de Equipa, DDJ).
const ROLES = ['CEO', 'TeamDirector', 'JuniorDistrictDirector'];

for (const role of ROLES) {
    // --- 1. Cada rótulo leva à sua rota — os dois, com destinos distintos. ---
    const onTeam = render(role, 'team');
    const t = tabs(onTeam);

    assert.ok(t.Equipa, `${role}: o separador «Equipa» não foi encontrado no painel`);
    assert.ok(t.Pessoal, `${role}: o separador «Pessoal» não foi encontrado no painel`);
    // Revisão: o painel é o do papel. Sem isto, o CEO desenhado com o painel
    // do DE (mesmos «Equipa»/«Pessoal») passava. «Carteiras» só existe no do
    // CEO. O DE e o DDJ têm separadores iguais: trocá-los não é visível aqui.
    assert.strictEqual(Boolean(t.Carteiras), role === 'CEO',
        `${role}: o separador «Carteiras» é só do painel do CEO — o painel desenhado não é o do papel`);
    assert.strictEqual(t.Equipa.href, '/__route__/dashboard.team',
        `${role}: o separador «Equipa» tem de abrir dashboard.team (a estrutura), abre ${t.Equipa.href}`);
    assert.strictEqual(t.Pessoal.href, '/__route__/dashboard',
        `${role}: o separador «Pessoal» tem de abrir dashboard (só o próprio), abre ${t.Pessoal.href}`);

    // --- 2. reference='team' abre a Equipa, e é a Equipa que fica ativa. ---
    assert.deepStrictEqual(bodies(onTeam), ['equipa'],
        `${role}: em reference=team o painel tem de abrir o corpo da Equipa e só esse`);
    assert.ok(onTeam.includes('payload-team'), `${role}: o payload da Equipa não chegou ao corpo aberto`);
    assert.strictEqual(t.Equipa.active, true, `${role}: em reference=team o separador ativo tem de ser «Equipa»`);
    assert.strictEqual(t.Pessoal.active, false, `${role}: em reference=team «Pessoal» não pode estar ativo`);

    // --- ...e reference='people' abre o Pessoal, e é o Pessoal que fica ativo. ---
    const onPeople = render(role, 'people');
    const p = tabs(onPeople);
    assert.deepStrictEqual(bodies(onPeople), ['pessoal'],
        `${role}: em reference=people o painel tem de abrir o corpo Pessoal e só esse`);
    assert.ok(onPeople.includes('payload-people'), `${role}: o payload do Pessoal não chegou ao corpo aberto`);
    assert.strictEqual(p.Pessoal.active, true, `${role}: em reference=people o separador ativo tem de ser «Pessoal»`);
    assert.strictEqual(p.Equipa.active, false, `${role}: em reference=people «Equipa» não pode estar ativo`);
}

console.log(`  ok - dashboardEquipaPessoalTabs (${ROLES.join(', ')}: «Equipa» → dashboard.team, «Pessoal» → dashboard, cada um abre o seu corpo)`);
