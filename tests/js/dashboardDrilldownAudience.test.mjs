// LF-1374 — todo o «Mais >>» de um contador diz DE QUEM é a lista que abre.
//
// PORQUE EXISTE, e porque é um ficheiro à parte. Já havia uma rede a comparar,
// cartão a cartão, o link do separador Equipa com o do Pessoal
// (tests/js/teamDashboardDrilldownLinks.test.mjs, PR #357). Ela compara a parte
// do link que diz O QUÊ — rota + filtros — e IGNORA a que diz de quem, porque
// essa é legitimamente diferente entre os dois separadores.
//
// O cartão «Pendentes» da Intermediação passou por essa rede sem a acordar: os
// DOIS separadores mandavam `route("processes")` nu, portanto eram iguais, e a
// comparação entre iguais não tem nada a dizer. O bloco de crédito estava
// dentro da varredura; o eixo da comparação é que era cego a este defeito.
//
// A propriedade que falta é outra, e é esta: um contador é sempre sobre um
// conjunto de pessoas — o próprio, no Pessoal; a equipa ou a rede, na Equipa —
// e um link que não nomeia ninguém abre o âmbito por omissão da página de
// destino, que é outro conjunto. Foi exatamente isso: cartão a 4 sobre um
// quadro de 6 (os processos do próprio diretor) na Equipa, e 2 sobre 4 no
// Pessoal.
//
// Vale para os dois separadores de propósito. No Pessoal de um consultor o
// defeito é invisível (a página já o fecha em si próprio), o que o torna pior,
// não melhor: passa despercebido até alguém com equipa abrir o mesmo cartão.
//
// Correr: `node tests/js/dashboardDrilldownAudience.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync, readFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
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

// `route()` a sério o suficiente para o URL ser lido de volta.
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

const dir = bundleDir('drilldown-audience-');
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

// O DDJ carrega os dois separadores com a mesma prop `resultados`.
const Dashboard = await compile('JuniorDistrictDirectorDashboard');

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const render = (reference, resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Dashboard, { role: 'JuniorDistrictDirector', reference, resultados }));
};

/** Mapa `nome do cartão` → href do seu «Mais >>» (null quando não tem link). */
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

// As formas que o «de quem» toma, POR DESTINO.
//
// Duas famílias de páginas, dois vocabulários, e nenhuma delas lê o da outra:
// a revisão de seguros (`proposal.review`) narra-se por `user_id` /`user_ids`;
// a área de crédito (`processes`, `process.*`) por `consultant_id` /
// `consultant_ids`. O marcador `scope=network` é comum às duas.
//
// PORQUE É POR DESTINO E NÃO UMA LISTA ÚNICA: com uma lista comum, trocar o
// `consultant_id` do `creditLink` por `user_id` — uma palavra, e os dois
// construtores irmãos 40 linhas acima NO MESMO FICHEIRO usam legitimamente
// `user_id` — deixava os três separadores verdes com o quadro a abrir sem
// estreitamento nenhum. Ou seja, o defeito F2 original inteiro, pela via do
// erro de escrita mais plausível que existe neste ficheiro. Uma chave só nomeia
// uma audiência se o destino a souber LER.
const ENUMERATED_BY_DESTINATION = [
    [/^\/__route__\/(processes|process\.)/, ['consultant_id', 'consultant_ids']],
    [/^\/__route__\/proposal\./, ['user_id', 'user_ids']],
];

// Os únicos papéis que um marcador pode nomear. Lidos do
// `DashboardController::NETWORK_MARKER_ROLES` — «o único sítio que decide», que
// os docblocks dos dois controladores citam — e não copiados para aqui: uma
// quarta cópia da lista era exatamente o que a revisão mandou desfazer.
const MARKER_ROLES = (() => {
    const php = readFileSync(join(root, 'app/Http/Controllers/DashboardController.php'), 'utf8');
    const match = php.match(/const NETWORK_MARKER_ROLES = \[([^\]]*)\]/);

    assert.ok(match, 'NETWORK_MARKER_ROLES não encontrada no DashboardController');

    const roles = [...match[1].matchAll(/'([^']+)'/g)].map((m) => m[1]);

    assert.ok(roles.length >= 3, `esperados pelo menos 3 papéis de marcador, lidos ${roles.length}`);

    return roles;
})();

/**
 * Um link nomeia a sua audiência se enumerar as pessoas NUMA CHAVE QUE O
 * DESTINO LÊ, ou se levar um marcador que o servidor saiba resolver.
 *
 * Aceitar «`scope` presente e não vazio» media a PRESENÇA DO PARÂMETRO, não a
 * propriedade: com esse predicado, um `route("processes", { scope: "equipa" })`
 * passava nos três separadores — e `scope=equipa` não é resolvido por ninguém,
 * por isso o link abria o quadro inteiro do papel, que é o defeito original.
 */
const namesItsAudience = (href, tabNetworkRole = null) => {
    const params = new URLSearchParams((href.split('?')[1] ?? ''));
    const entry = ENUMERATED_BY_DESTINATION.find(([pattern]) => pattern.test(href));

    assert.ok(entry, `destino desconhecido nesta rede, e por isso não verificado: ${href}`);

    // LF-100292 — o ramo do marcador era cego: devolvia `true` para QUALQUER
    // destino e QUALQUER dos três papéis. Um `scope=network&network_role=
    // TeamDirector` num cartão que conta consultores passava, e abria a lista
    // de outro conjunto. O marcador só nomeia a audiência quando (a) o destino
    // é um dos que o sabem resolver (os mesmos que a tabela acima lista) e (b)
    // o papel que nomeia é o de que O SEPARADOR fala — o do payload da rede,
    // que não é o que o link diz de si próprio.
    if (params.get('scope') === 'network') {
        return tabNetworkRole !== null
            && MARKER_ROLES.includes(params.get('network_role'))
            && params.get('network_role') === tabNetworkRole;
    }

    return entry[1].some((key) => {
        const value = params.get(key);
        return value !== null && value !== '';
    });
};

// --- fixtures ---------------------------------------------------------------

// O link «Por registar» não é construído pelo componente: vem pronto do
// servidor, no payload, e já sabe de quem é. É a ÚNICA isenção, e é detetada
// por comparação com o próprio payload — não por nome de cartão —, para que
// passar a construí-lo no componente o traga automaticamente para a rede.
const SERVER_BUILT_ROUTE = '/__route__/financial.escriturados';

const STATUSES = {
    policies: { aprovadas: 4, canceladas: 2, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 1, pendentes: 3, refused_status_id: 7 },
    fundings: { efetuadas: 1, agendadas: 1, aguardam_registo: 1, aguardam_registo_route: SERVER_BUILT_ROUTE },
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

const teamPayload = (extra = {}) => ({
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
        ...extra,
    },
});

// --- a rede -----------------------------------------------------------------

// O 4.º valor é o papel de que o separador fala (null fora da rede): é contra
// ele, e não contra o que o link diz de si, que o marcador é confrontado.
const TABS = [
    ['Pessoal', 'people', personal, null],
    ['Equipa', 'team', teamPayload(), null],
    // A rede do Coordenador Nacional: aqui a audiência viaja como marcador em
    // vez de lista de ids, e tem de continuar a contar como audiência.
    ['Rede', 'team', teamPayload({ network: true, network_role: 'Consultant' }), 'Consultant'],
];

let checked = 0;
let exemptions = 0;

for (const [tabName, reference, resultados, tabNetworkRole] of TABS) {
    for (const [sectorName, search] of [['seguros', ''], ['financiamentos', '?sector=fundings']]) {
        const cards = drilldowns(render(reference, resultados, search));

        for (const [name, href] of cards) {
            if (href === null) continue;

            if (href === SERVER_BUILT_ROUTE) {
                exemptions += 1;
                continue;
            }

            assert.ok(
                namesItsAudience(href, tabNetworkRole),
                `${tabName} · ${sectorName}: o «Mais >>» de «${name}» não diz de quem é a lista que abre — `
                + `abre o âmbito por omissão da página de destino, que é outro conjunto.\n  ${href}`,
            );

            checked += 1;
        }
    }

    console.log(`ok - ${tabName}: todos os «Mais >>» nomeiam a sua audiência`);
}

// Pisos, para que a rede não fique verde sobre o vazio: 10 links por
// separador × 3 separadores, e exatamente uma isenção por separador/setor de
// financiamentos.
assert.ok(checked >= 30, `esperados pelo menos 30 «Mais >>» verificados, verificados ${checked}`);
assert.strictEqual(exemptions, 3, `esperada 1 isenção por separador (o link que o servidor constrói), houve ${exemptions}`);
console.log(`ok - ${checked} «Mais >>» verificados, ${exemptions} isenções (links construídos pelo servidor)`);

// E o caso nomeado, para a razão de o ficheiro existir não depender de se saber
// ler a varredura acima.
{
    const equipa = drilldowns(render('team', teamPayload(), '?sector=fundings'));
    const href = equipa.get('Pendentes');

    assert.ok(
        new URLSearchParams(href.split('?')[1] ?? '').get('consultant_ids'),
        'Equipa · Financiamentos: «Pendentes» voltou a abrir o quadro sem as pessoas do contador (LF-1374)',
    );
    console.log('ok - Equipa · Financiamentos: «Pendentes» leva as pessoas do contador');
}

// O predicado em si, com os casos que a varredura acima não gera sozinha — sem
// isto uma regressão do ramo do marcador só se veria com um defeito de produção.
{
    const processes = '/__route__/processes';
    const review = '/__route__/proposal.review';
    const marker = (base, role) => `${base}?scope=network&network_role=${role}`;

    assert.ok(namesItsAudience(marker(processes, 'Consultant'), 'Consultant'), 'o marcador certo vale');
    assert.ok(namesItsAudience(marker(review, 'Consultant'), 'Consultant'), 'nos dois destinos que o resolvem');
    assert.ok(!namesItsAudience(marker(processes, 'TeamDirector'), 'Consultant'),
        'outro dos três papéis, num separador que conta consultores, abre a lista de outro conjunto');
    assert.ok(!namesItsAudience(marker(processes, 'CEO'), 'Consultant'), 'um papel que não é de marcador');
    assert.ok(!namesItsAudience(marker(processes, 'Consultant'), null),
        'um marcador num separador que não é de rede não nomeia ninguém');
    assert.ok(namesItsAudience(`${processes}?consultant_ids=1,2`, null), 'a lista enumerada continua a valer');
    assert.throws(() => namesItsAudience(marker('/__route__/unknown.page', 'Consultant'), 'Consultant'),
        /destino desconhecido/, 'um destino que não resolve o marcador não passa por ter o parâmetro');
    console.log('ok - o ramo do marcador confronta destino e papel do separador');
}
