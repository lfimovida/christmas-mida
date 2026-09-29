// LF-100336 — o chip ao lado de «Produção · …» e de «Produção por …» diz o que
// é verdade depois do #367, que tirou o interruptor «Individual / Com equipa».
//
// Antes: num separador de ramo de um Coordenador (DDJ's / DE's / C's, sem ser
// rede) o servidor manda scope = 'personal' com scope_available = true, e os
// dois chips diziam «Individual» — um modo que já não se escolhe.
//
// Agora (structureChip.js):
//   • separador Equipa com estrutura abaixo de alguém → «Inclui a estrutura»
//     nos DOIS chips (gráfico e lista) — é a âncora positiva;
//   • separador de ramo → nenhum chip, e o ⓘ da lista diz que cada pessoa conta
//     só a própria produção;
//   • separador de rede (scope_available = false) → nenhum chip.
// Em nenhum dos três aparece «Individual» nem «Com equipa».
//
// Renderiza o Team.jsx VERDADEIRO (gráficos + lista), não o chip isolado: o
// defeito era a ligação Team.jsx → ProductionChart, não só o texto.
//
// Correr: `node tests/js/dashboardStructureChip.test.mjs`.
import test from 'node:test';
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
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel/equipa' } };
export const usePage = () => ({ props: { objectiveShortcuts: [] } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

// O InfoTip é um Popover Radix cujo texto só existe aberto: troca-se por um
// stub que o imprime em linha, para o ⓘ da lista poder ser lido.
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
const dir = mkdtempSync(join(cache, 'structure-chip-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);

const out = join(dir, 'Team.mjs');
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
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
    plugins: [{
        name: 'infotip-stub',
        setup(b) {
            b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});
const Team = (await import(pathToFileURL(out).href)).default;

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

/** O payload do buildTeamPayload, nas três formas que o servidor manda hoje. */
const payload = ({ scope, scopeAvailable, network = false }) => ({
    policies: { aprovadas: 75, canceladas: 6, active_status_id: 1, cancelled_status_id: 2 },
    proposals_insurance: { negadas: 0, pendentes: 0, refused_status_id: 7 },
    fundings: { efetuadas: 2, agendadas: 1, aguardam_registo: 0, aguardam_registo_route: null },
    proposals_funding: { escriturados: 2, descontinuados: 9, cancelados: 0, recusados_rgpd: 1, pendentes: 5 },
    teamProduction: {
        seguros: [{ name: 'Diretora A', value: 1200.5, avatar: null }],
        financiamentos: [{ name: 'Diretora A', value: 250000, avatar: null }],
        idle: { seguros: 1, financiamentos: 1 },
        scope,
        scope_available: scopeAvailable,
        funding_in_progress: 0,
    },
    team: {
        members: [
            { id: 11, name: 'Diretora A', photo: null, role: 'Diretor Distrital Júnior', team_size: scope === 'team' ? 4 : null },
            { id: 12, name: 'Diretor B', photo: null, role: 'Diretor Distrital Júnior', team_size: scope === 'team' ? 0 : null },
        ],
        selected: null,
        scope,
        scope_available: scopeAvailable,
        members_noun: 'diretores distritais júnior',
        scope_ids: scope === 'team' ? [11, 12, 13, 14, 15, 16] : [11, 12],
        roots: [11, 12],
        network,
        network_role: network ? 'JuniorDistrictDirector' : null,
    },
    production: { insurance: { yearly: Array(12).fill(0), monthly: [] }, funding: { yearly: Array(12).fill(0), monthly: [] } },
});

const SHAPES = {
    // team(): subárvores contadas, e há quem tenha pessoas abaixo.
    equipa: payload({ scope: 'team', scopeAvailable: true }),
    // ddjs()/des()/cs() de um Coordenador: cada pessoa só por ela, mas os
    // membros têm estrutura — exatamente o caso em que aparecia «Individual».
    ramo: payload({ scope: 'personal', scopeAvailable: true }),
    // Separador de rede do Coordenador Nacional.
    rede: payload({ scope: 'personal', scopeAvailable: false, network: true }),
};

const render = (resultados, search = '') => {
    globalThis.window.location.search = search;
    return renderToStaticMarkup(React.createElement(Team, { resultados }));
};

const chips = (html) => (html.match(/Inclui a estrutura/g) ?? []).length;
const listHint = (html) => {
    // Sobre o HTML cru: o rótulo leva aspas («Como é feita "…"»), que só
    // descodificadas partiriam o atributo.
    const m = html.match(/<span data-infotip="Como é feita [^"]*">([\s\S]*?)<\/span>/);
    return m ? decode(m[1].replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim() : null;
};

for (const [sector, search] of [['Seguros', ''], ['Financiamentos', '?sector=fundings']]) {
    test(`${sector} · Equipa com estrutura: o gráfico e a lista dizem «Inclui a estrutura»`, () => {
        const html = render(SHAPES.equipa, search);
        // Âncora positiva: os dois chips estão lá (gráfico + lista).
        assert.strictEqual(chips(html), 2, `esperava 2 chips «Inclui a estrutura», vi ${chips(html)}`);
        assert.match(listHint(html) ?? '', /conta também com a produção da estrutura abaixo dela/);
        assert.doesNotMatch(html, /Individual|Com equipa/);
    });

    test(`${sector} · separador de ramo: nem «Individual» nem chip de estrutura`, () => {
        const html = render(SHAPES.ramo, search);
        // Âncora positiva: a lista e o gráfico desenharam-se — o silêncio não
        // é um componente que deixou de aparecer.
        assert.match(html, /data-dashboard-card="Produção por diretor distrital júnior"/);
        assert.match(html, /data-dashboard-card="Produção · (Seguros|Financiamentos)"/);
        assert.match(listHint(html) ?? '', /conta só a própria produção, sem a de quem está abaixo dela/);
        assert.doesNotMatch(html, /Individual/);
        assert.doesNotMatch(html, /Com equipa/);
        assert.strictEqual(chips(html), 0);
    });

    test(`${sector} · separador de rede: nenhum chip`, () => {
        const html = render(SHAPES.rede, search);
        assert.match(decode(html), /Rede L&F/);
        assert.match(html, /data-dashboard-card="Produção por diretor distrital júnior"/);
        assert.doesNotMatch(html, /Individual|Com equipa/);
        assert.strictEqual(chips(html), 0);
        assert.doesNotMatch(listHint(html) ?? '', /estrutura|abaixo dela/);
    });
}
