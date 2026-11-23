// LF-1795 / LF-100269 — nenhuma rota do painel pode abrir em branco a um papel
// que o mapa deixa entrar.
//
// O bug: Pages/Dashboard/Index.jsx não tinha ramo para o SuperAdmin e caía no
// painel de Consultor (Pessoal · Leads · Cobranças), mas
// DashboardAccess::ROUTE_ROLES abre-lhe 8 rotas (analyse, contracts, payments,
// expenses, total, credit, wallets, production): 200 com a página vazia.
// Decisão do André (22/09): o SuperAdmin herda o painel do CEO.
//
// Este teste é a guarda genérica pedida no LF-100269 («um 200 com corpo vazio
// devia ser uma falha»): lê o mapa ROUTE_ROLES do próprio PHP e, para CADA
// rota e CADA papel que ela deixa entrar, desenha a página real com esse papel
// e reference = o nome da rota. Os corpos dos separadores são stubs que dizem
// quem são; passa se a referência abre pelo menos um corpo que não aparece com
// uma referência inexistente (assim um componente sempre visível não conta).
// Também verifica que o painel do SuperAdmin não desenha separadores que a
// rota lhe recusa, e que o do CEO continua com todos.
//
// Correr: `node tests/js/dashboardRouteDrawsPanel.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// --- O mapa, lido do PHP (uma só verdade). ---
const php = readFileSync(join(root, 'app/Http/Middleware/DashboardAccess.php'), 'utf8');
const constList = (name) => {
    const m = php.match(new RegExp(`const ${name} = \\[([^\\]]*)\\]`));
    assert.ok(m, `DashboardAccess::${name} não encontrado`);
    return [...m[1].matchAll(/'([A-Za-z]+)'/g)].map((x) => x[1]);
};
const routeRolesSrc = php.slice(php.indexOf('const ROUTE_ROLES = ['), php.indexOf('];', php.indexOf('const ROUTE_ROLES = [')));
const ROUTE_ROLES = {};
for (const m of routeRolesSrc.matchAll(/^\s*'(dashboard\.[a-z]+)'\s*=>\s*\[([^\]]*)\]/gm)) {
    const roles = [...m[2].matchAll(/'([A-Za-z]+)'/g)].map((x) => x[1]);
    for (const s of m[2].matchAll(/\.\.\.self::([A-Z_]+)/g)) roles.push(...constList(s[1]));
    ROUTE_ROLES[m[1]] = [...new Set(roles)];
}
assert.ok(Object.keys(ROUTE_ROLES).length >= 12, `ROUTE_ROLES lido com ${Object.keys(ROUTE_ROLES).length} rotas: o parser deixou de o reconhecer`);
assert.ok(ROUTE_ROLES['dashboard.analyse'].includes('SuperAdmin'), 'o mapa lido não tem o SuperAdmin em analyse: parser errado');
assert.ok(ROUTE_ROLES['dashboard.wallets'].includes('SuperAdmin'), 'o spread NAMED_WALLET_ROLES não foi resolvido');

const deniedFor = (role) => Object.keys(ROUTE_ROLES).filter((r) => !ROUTE_ROLES[r].includes(role));

// --- A página real; os corpos dos separadores trocados por stubs. ---
let currentProps = {};
globalThis.__lfPageProps = () => currentProps;
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel' } };
export const usePage = () => ({ props: globalThis.__lfPageProps() });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;
const LAYOUT_STUB = `
import React from 'react';
export default function Layout({ children }) { return React.createElement('main', null, children); }
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
const FEATURES_STUB = `export const useFeatures = () => ({ experimental: globalThis.__lfPageProps().__experimental === true });`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const dir = bundleDir('route-draws-panel-');
const stubPath = {};
for (const [name, src] of Object.entries({ inertia: INERTIA_STUB, layout: LAYOUT_STUB, nothing: NULL_STUB, features: FEATURES_STUB })) {
    stubPath[name] = join(dir, `${name}-stub.js`);
    writeFileSync(stubPath[name], src);
}
const bodyStubs = new Map();
const bodyStub = (name) => {
    if (!bodyStubs.has(name)) {
        const p = join(dir, `body-${name.replace(/[^A-Za-z0-9]/g, '_')}.js`);
        writeFileSync(p, `import React from 'react';\nexport default function Body() { return React.createElement('section', { 'data-tab-body': ${JSON.stringify(name)} }); }\n`);
        bodyStubs.set(name, p);
    }
    return bodyStubs.get(name);
};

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
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': stubPath.inertia },
    plugins: [{
        name: 'stubs',
        setup(b) {
            const PANEL_DIR = '/resources/js/Components/Dashboard/';
            b.onResolve({ filter: /.*/ }, (args) => {
                const from = args.importer.replace(/\\/g, '/');
                if (/Hooks\/useFeatures$/.test(args.path)) return { path: stubPath.features };
                if (from.endsWith('/Pages/Dashboard/Index.jsx') && args.path.startsWith('@/')) {
                    if (/\/DashboardLayout$/.test(args.path)) return { path: stubPath.layout };
                    if (args.path.startsWith('@/Components/Dashboard/')) return undefined; // os painéis, reais
                    return { path: stubPath.nothing };
                }
                // Dentro de um painel: os botões são reais, tudo o resto do
                // Dashboard/ é um corpo que diz quem é, o resto é vazio.
                if (from.includes(PANEL_DIR) && !from.includes('/body-') && args.path.startsWith('@/')) {
                    if (/\/(NavButton|ChargesNavButton)$/.test(args.path)) return undefined;
                    if (args.path.startsWith('@/Components/Dashboard/')) return { path: bodyStub(args.path.split('/').pop()) };
                    return { path: stubPath.nothing };
                }
                if (from.includes(PANEL_DIR) && args.path.startsWith('./')) return { path: bodyStub(args.path.split('/').pop()) };
                return undefined;
            });
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: Dashboard } = await import(pathToFileURL(out).href);

const render = (role, reference, { experimental = true } = {}) => {
    currentProps = { auth: { user: { name: 'Ana Matos', roles: [], can_access_insurance: true } }, objectiveShortcuts: [], deniedDashboardPanels: deniedFor(role), __experimental: experimental };
    return renderToStaticMarkup(React.createElement(Dashboard, {
        auth: currentProps.auth, role, reference, resultados: {},
    }));
};
const bodies = (html) => new Set([...html.matchAll(/data-tab-body="([^"]+)"/g)].map((m) => m[1]));
const tabHrefs = (html) => [...html.matchAll(/<a href="\/__route__\/([^"]+)">/g)].map((m) => m[1]);

// --- 1. Cada rota abre um corpo a cada papel que deixa entrar. ---
const blank = [];
let checked = 0;
for (const [routeName, roles] of Object.entries(ROUTE_ROLES)) {
    const reference = routeName.replace(/^dashboard\./, '');
    for (const role of roles) {
        const none = bodies(render(role, '__nenhuma__'));
        const drawn = [...bodies(render(role, reference))].filter((b) => !none.has(b));
        checked++;
        if (drawn.length === 0) blank.push(`${role} em ${routeName}`);
    }
}
assert.deepStrictEqual(blank, [],
    `rotas que o mapa abre e o painel do papel não desenha (página em branco com 200):\n  ${blank.join('\n  ')}`);

// --- 2. O SuperAdmin tem o painel do CEO, sem os separadores recusados. ---
const sa = tabHrefs(render('SuperAdmin', 'analyse'));
assert.ok(sa.includes('dashboard.wallets') && sa.includes('dashboard.production'),
    `SuperAdmin: o painel desenhado não é o do CEO (separadores: ${sa.join(', ')})`);
for (const r of deniedFor('SuperAdmin')) {
    assert.ok(!sa.includes(r), `SuperAdmin: o separador ${r} é-lhe recusado pela rota e não pode aparecer`);
}
for (const r of ['dashboard.analyse', 'dashboard.contracts', 'dashboard.payments', 'dashboard.expenses', 'dashboard.total', 'dashboard.credit', 'dashboard.production']) {
    assert.ok(sa.includes(r), `SuperAdmin: falta o separador ${r}, que a rota lhe abre`);
}

// --- 3. O CEO continua com todos (nada lhe é recusado). ---
assert.deepStrictEqual(deniedFor('CEO'), [], 'o CEO passou a ter rotas recusadas no mapa: rever este teste');
const ceo = tabHrefs(render('CEO', 'people'));
for (const r of Object.keys(ROUTE_ROLES)) {
    assert.ok(ceo.includes(r), `CEO: perdeu o separador ${r}`);
}

// --- 3b. LF-100838: os separadores não são um componente definido dentro do render. ---
// Um `const Tab = (props) => <NavButton/>` dentro de CEODashboard é um tipo novo
// a cada render: o React desmonta e volta a montar todos os botões. O render
// estático acima não o vê (dá o mesmo HTML), por isso a guarda é ao código.
{
    const src = readFileSync(join(root, 'resources/js/Components/Dashboard/CEODashboard.jsx'), 'utf8');
    const body = src.slice(src.indexOf('export default function CEODashboard'));
    const inner = body.match(/^\s+const ([A-Z]\w*) = \([^)]*\) =>/m);
    assert.ok(!inner, `CEODashboard: o componente ${inner?.[1]} está definido dentro do render (LF-100838)`);
}

// --- 4. LF-1796 / LF-1797: o que o painel de CADA papel desenha, rota a rota. ---
// tests/fixtures/dashboard_panel_draws.json diz, por papel do RolesSeeder, que
// separadores (references) o painel desenha. Este teste prova que o ficheiro
// diz a verdade (igualdade exata com o render real); o
// tests/Feature/DashboardRouteLandsOnDrawnTabTest.php prova o outro lado: toda
// a rota /painel que responde 200 a um papel aterra numa reference que está na
// lista dele. Juntos: nenhuma rota do painel responde 200 em branco, incluindo
// as SELF_SCOPED (Pessoal, Leads, Cobranças), que qualquer papel abre.
// 'people' é a página de entrada: conta se desenhar alguma coisa (o painel do
// Marketing não tem separadores e desenha sempre o mesmo); as outras só contam
// se abrirem um corpo que não aparece sem referência.
const fixture = JSON.parse(readFileSync(join(root, 'tests/fixtures/dashboard_panel_draws.json'), 'utf8'));
const ALL_REFS = ['people', 'leads', 'charges', ...Object.keys(ROUTE_ROLES).map((r) => r.replace(/^dashboard\./, ''))];
const drawsFor = (role) => {
    const pageRole = role.replace(/ /g, '');
    const none = bodies(render(pageRole, '__nenhuma__'));
    return ALL_REFS.filter((ref) => {
        const got = bodies(render(pageRole, ref));
        return ref === 'people' ? got.size > 0 : [...got].some((b) => !none.has(b));
    }).sort();
};
const actual = Object.fromEntries(Object.keys(fixture.roles).map((role) => [role, drawsFor(role)]));
if (process.env.LF_PRINT_PANEL_DRAWS) console.log(JSON.stringify(actual, null, 2));
for (const role of Object.keys(fixture.roles)) {
    assert.deepStrictEqual(actual[role], [...fixture.roles[role]].sort(),
        `${role}: o painel desenha [${actual[role].join(', ')}] mas dashboard_panel_draws.json diz [${fixture.roles[role].join(', ')}]`);
}
// O Marketing tem de desenhar as Leads (o cartão da página inicial leva-o lá).
assert.ok(actual.MarketingDirector.includes('leads'), 'MarketingDirector: /painel/leads voltou a desenhar a página do Marketing');

console.log(`  ok - dashboardRouteDrawsPanel (${checked} pares rota×papel do ROUTE_ROLES desenham um corpo; SuperAdmin = painel do CEO sem ${deniedFor('SuperAdmin').length} separadores recusados; ${Object.keys(fixture.roles).length} papéis iguais ao dashboard_panel_draws.json)`);
