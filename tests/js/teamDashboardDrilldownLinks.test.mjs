// LF-1374 — cada «Mais >>» do separador Equipa abre a MESMA seleção que o seu
// homónimo do separador Pessoal.
//
// PORQUE EXISTE. `Team.jsx` chamava `proposalsLink()` sem argumento no cartão
// «Pendentes» dos seguros, enquanto `Personal.jsx` chamava
// `proposalsLink('pending')`. O contador estava certo (conta os seis estados
// pendentes) e o link abria a lista inteira do período — em validação de
// browser, cartão a 0 e lista a 1. E não era um cartão de um dashboard: o
// `Team.jsx` é o separador Equipa/rede de CINCO dashboards (CEO, Coordenador,
// Coordenador Nacional, Diretor de Equipa e DDJ), por isso o mesmo link
// partido aparecia em todos.
//
// O QUE ESTE FICHEIRO FIXA: a FAMÍLIA, não a linha. Renderiza as duas árvores
// com o MESMO payload de estados e compara, cartão a cartão, a parte do link
// que diz O QUE mostrar — rota + filtros. O que diz DE QUEM (user_id,
// user_ids, team_roots, scope, network_role, consultant_id, consultant_ids) é legitimamente
// diferente entre os dois separadores e fica de fora da comparação. Assim, um
// «Mais >>» futuro que perca o filtro do lado da Equipa parte aqui, seja qual
// for o cartão — foi essa a falha, não o `'pending'` em si.
//
// O que NÃO fixa: se o conjunto que o link abre é mesmo o conjunto que o
// cartão contou. Isso atravessa a fronteira para o servidor e está em
// tests/Feature/TeamDashboardPendingDrilldownTest.php.
//
// Mesmo harness do tests/js/teamDashboardTooltips.test.mjs (LF-1391): o
// componente é compilado a sério e renderizado em SSR, com `route()` a
// serializar os parâmetros para o URL poder ser lido de volta.
//
// Correr: `node tests/js/teamDashboardDrilldownLinks.test.mjs`.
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

// `route()` a sério o suficiente para o URL ser lido de volta: o que interessa
// a este teste são os parâmetros, não o caminho.
globalThis.route = (name, params = {}) => {
    const search = new URLSearchParams();
    for (const [key, value] of Object.entries(params ?? {})) {
        if (value === undefined || value === null) continue;
        search.append(key, String(value));
    }
    const qs = search.toString();
    return `/__route__/${name}${qs ? `?${qs}` : ''}`;
};
globalThis.window = { location: { search: '', pathname: '/painel/equipa', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'team-drilldown-'));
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

// O DDJ é o dashboard que carrega os DOIS separadores — Pessoal (Personal.jsx)
// e Equipa (Team.jsx) — com a mesma prop `resultados`, que é o que permite
// compará-los lado a lado.
const Dashboard = await compile('JuniorDistrictDirectorDashboard');

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const render = (reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Dashboard, { role: 'JuniorDistrictDirector', reference, resultados }));
};

/**
 * Mapa `nome do cartão` → href do seu «Mais >>» (ou null se não tiver link).
 *
 * Os cartões são irmãos no HTML, por isso o bloco de cada um vai da sua marca
 * até à marca seguinte. Encontrados pela marca `data-dashboard-card`, nunca por
 * uma lista escrita à mão: um cartão novo entra na rede sozinho.
 */
const drilldowns = (html) => {
    const marks = [...html.matchAll(/data-dashboard-card="([^"]*)"/g)];
    const found = new Map();

    marks.forEach((mark, i) => {
        const name = decode(mark[1]);
        const slice = html.slice(mark.index, i + 1 < marks.length ? marks[i + 1].index : undefined);
        const link = slice.match(/<a href="([^"]*)"[^>]*>(?:(?!<\/a>).)*?Mais &gt;&gt;/s);
        found.set(name, link ? decode(link[1]) : null);
    });

    return found;
};

/** A parte do link que diz O QUE mostrar: rota + filtros, sem o «de quem». */
const SCOPING = new Set(['user_id', 'user_ids', 'team_roots', 'scope', 'network_role', 'consultant_id', 'consultant_ids']);

const selection = (href) => {
    if (href === null) return null;

    const [path, qs = ''] = href.split('?');
    const params = [...new URLSearchParams(qs).entries()]
        .filter(([key]) => !SCOPING.has(key))
        .sort(([a], [b]) => a.localeCompare(b));

    return `${path}?${params.map(([k, v]) => `${k}=${v}`).join('&')}`;
};

// --- fixtures ---------------------------------------------------------------
//
// Os MESMOS ids de estado dos dois lados, de propósito: é a única forma de a
// comparação ter significado. Se os dois separadores recebessem ids
// diferentes, links diferentes seriam normais e o teste não veria nada.
const STATUSES = {
    policies: { aprovadas: 4, canceladas: 2, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 1, pendentes: 3, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 1, aguardam_registo: 1, aguardam_registo_route: '/__route__/fundings.awaiting' },
    proposals_funding: { escriturados: 2, descontinuados: 1, cancelados: 1, recusados_rgpd: 1, pendentes: 2 },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
};

const personal = {
    ...STATUSES,
    viewer_id: 7,
    api: { current: '1234.56', max: 20000, wallet_unlocked: false },
    funding: { current: 50000, max: 375000 },
    topWorkers: { seguros: [], financiamentos: [], scope_label: 'Consultores', ranking_tab: 'consultants', basis_matters: true },
};

const team = {
    ...STATUSES,
    teamProduction: {
        seguros: [{ name: 'Membro A', value: 1200.5, avatar: null }],
        financiamentos: [],
        idle: { seguros: 1, financiamentos: 0 },
        scope: 'team',
        scope_available: true,
        funding_in_progress: 3,
    },
    team: {
        members: [
            { id: 11, name: 'Membro A', photo: null, role: 'Consultor', team_size: 2 },
            { id: 12, name: 'Membro B', photo: null, role: 'Consultor', team_size: 0 },
        ],
        selected: null,
        scope: 'team',
        scope_available: true,
        members_noun: 'consultores',
        scope_ids: [11, 12, 13],
        roots: [11, 12],
        drilldown_limited: false,
    },
};

// --- a comparação, setor a setor -------------------------------------------

// O PISO: os onze «Mais >>» que os dois separadores têm hoje. Sem isto, um
// cartão que perdesse o link de vez sairia dos dois lados ao mesmo tempo e a
// comparação ficaria verde sobre o vazio.
const FLOOR = {
    seguros: ['Ativas', 'Canceladas', 'Recusadas', 'Pendentes'],
    financiamentos: ['Por registar', 'Agendadas', 'Escriturados', 'Descontinuados', 'Cancelados', 'RGPD recusado', 'Pendentes'],
};

let compared = 0;

for (const [sector, search] of [['seguros', ''], ['financiamentos', '?sector=fundings']]) {
    const own = drilldowns(render('people', personal, search));
    const equipa = drilldowns(render('team', team, search));

    for (const name of FLOOR[sector]) {
        assert.ok(own.has(name), `Pessoal · ${sector}: cartão «${name}» desapareceu`);
        assert.ok(equipa.has(name), `Equipa · ${sector}: cartão «${name}» desapareceu`);
        assert.ok(own.get(name), `Pessoal · ${sector}: cartão «${name}» perdeu o «Mais >>»`);
        assert.ok(equipa.get(name), `Equipa · ${sector}: cartão «${name}» perdeu o «Mais >>»`);
    }

    // E a rede propriamente dita: TODOS os cartões com link dos dois lados,
    // não só os do piso.
    for (const [name, href] of equipa) {
        if (href === null || !own.has(name)) continue;

        const mine = selection(own.get(name));
        const theirs = selection(href);

        assert.strictEqual(
            theirs,
            mine,
            `Equipa · ${sector}: o «Mais >>» de «${name}» abre outra seleção que o do Pessoal\n`
            + `  Pessoal: ${mine}\n  Equipa:  ${theirs}`,
        );

        compared += 1;
    }

    // Um cartão com link no Pessoal e sem link na Equipa não é uma diferença
    // legítima: é o mesmo defeito noutra forma (o número fica sem destino).
    for (const [name, href] of own) {
        if (href === null) continue;
        if (!equipa.has(name)) continue;
        assert.ok(equipa.get(name), `Equipa · ${sector}: «${name}» tem «Mais >>» no Pessoal e nenhum aqui`);
    }

    console.log(`ok - ${sector}: ${FLOOR[sector].length} cartões do piso presentes e comparados`);
}

assert.ok(compared >= 11, `esperados pelo menos 11 «Mais >>» comparados, comparados ${compared}`);
console.log(`ok - ${compared} «Mais >>» comparados entre Pessoal e Equipa`);

// E o caso nomeado, para que a razão de o ficheiro existir não dependa de se
// saber ler a comparação genérica acima.
{
    const equipa = drilldowns(render('team', team, ''));
    const href = equipa.get('Pendentes');
    assert.ok(
        new URLSearchParams(href.split('?')[1] ?? '').get('status_id'),
        'Equipa · Seguros: «Pendentes» voltou a abrir a lista sem filtro de estado (LF-1374)',
    );
    console.log('ok - Equipa · Seguros: «Pendentes» leva o filtro de estado');
}
