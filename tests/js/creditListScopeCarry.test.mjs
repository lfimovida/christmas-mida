// LF-1374 — o estreitamento de uma lista de crédito sobrevive ao clique
// seguinte, e tem um ✕ que o desfaz por inteiro.
//
// DUAS PROPRIEDADES, e são as duas metades da mesma coisa:
//
//   1. TRANSPORTE. Chegar ao quadro a partir de um contador estreita-o, e a
//      página di-lo num chip; mas cada navegação interna era um `route(...)`
//      nu, que reconstrói o URL pelo nome da rota e deita fora a query string.
//      Medido: coluna a 4, clique, lista de 6 — com o chip ainda no ecrã a
//      afirmar um filtro ativo. Um ecrã que AFIRMA um filtro que o clique
//      seguinte descarta é pior do que um que não diz nada.
//
//   2. REVERSIBILIDADE. O ✕ do chip apagava `consultant_ids` + `team_roots`.
//      No caminho do marcador de rede nenhum dos dois está no URL, por isso o
//      «undo» reconstruía a mesma página: mesmo chip, mesmo total, nada
//      desfeito. É a armadilha que o `activeListFilters()` do servidor
//      documenta ao esconder o chip do consultor — um ✕ que não muda nada diz
//      ao leitor que há mais por trás do que há.
//
// A causa era uma só: DUAS LISTAS de chaves, uma para estreitar e outra para
// limpar, que cresceram em alturas diferentes. Por isso o que este ficheiro
// prende antes de tudo é que elas são UMA — se voltarem a ser duas, parte aqui,
// e não no browser de alguém.
//
// Correr: `node tests/js/creditListScopeCarry.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'credit-scope-'));

// O chip importa o `@inertiajs/react` (o `router`, para recarregar a página ao
// limpar um filtro), que arrasta o axios e o form-data para dentro do bundle.
// Nada disso tem que ver com o que aqui se mede — a lista de chaves — e o
// form-data usa `require` dinâmico, que um bundle ESM não sabe resolver.
const inertiaStub = join(dir, 'inertia-stub.js');
writeFileSync(inertiaStub, `
import React from 'react';
export const router = { get() {}, visit() {} };
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
`);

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
globalThis.window = { location: { search: '', pathname: '/processos', origin: 'http://localhost' } };

const bundle = async (entry, name) => {
    const out = join(dir, `${name}.mjs`);
    await build({
        entryPoints: [join(root, entry)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
        banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.svg': 'dataurl', '.png': 'dataurl' },
    });
    return import(pathToFileURL(out).href);
};

const { CREDIT_SCOPE_KEYS, creditScopeParams, creditRoute } =
    await bundle('resources/js/lib/creditListScope.js', 'scope');
const { TEAM_KEYS } = await bundle('resources/js/Components/ProcessManagement/ActiveListFilters.jsx', 'chip');

test('as chaves que estreitam e as que o ✕ limpa são uma só lista', () => {
    // O chip do consultor tem o seu próprio ✕; todas as outras pertencem ao
    // chip de equipa. Um par vazio de ambos os lados seria uma chave que
    // estreita sem se poder limpar — que foi o defeito.
    assert.deepStrictEqual(
        [...TEAM_KEYS, 'consultant_id'].sort(),
        [...CREDIT_SCOPE_KEYS].sort(),
        'uma chave que estreita e não é limpa (ou o contrário) deixa o ✕ inerte',
    );

    // E o marcador de rede em particular, que foi a chave por onde isto se
    // partiu: está nas duas.
    for (const key of ['scope', 'network_role']) {
        assert.ok(CREDIT_SCOPE_KEYS.includes(key), `${key} tem de estreitar`);
        assert.ok(TEAM_KEYS.includes(key), `${key} tem de ser limpa pelo ✕`);
    }
});

test('uma navegação interna leva o estreitamento do URL atual', () => {
    const search = '?consultant_ids=11,12&team_roots=11&irrelevante=x';

    assert.deepStrictEqual(creditScopeParams(search), {
        consultant_ids: '11,12',
        team_roots: '11',
    }, 'leva as chaves de âmbito e mais nenhuma');

    assert.strictEqual(
        creditRoute('process.stage', { stage: 'Documentos Aprovados' }, search),
        '/__route__/process.stage?stage=Documentos+Aprovados&consultant_ids=11%2C12&team_roots=11',
    );
});

test('o marcador de rede também viaja, e viaja inteiro', () => {
    const search = '?scope=network&network_role=Consultant';

    assert.deepStrictEqual(creditScopeParams(search), {
        scope: 'network',
        network_role: 'Consultant',
    });

    // Meio marcador não é resolvido por ninguém: o `network_role` sozinho não
    // estreita nada e o `scope` sozinho também não. Têm de andar juntos, e é o
    // helper que garante que andam.
    const url = creditRoute('process.completed', { status: 'escriturados' }, search);
    const params = new URLSearchParams(url.split('?')[1]);

    assert.strictEqual(params.get('scope'), 'network');
    assert.strictEqual(params.get('network_role'), 'Consultant');
});

test('um quadro sem estreitamento continua sem estreitamento', () => {
    // O transporte é opt-in: quem entra em /processos pelo menu não pode
    // apanhar um filtro do nada.
    assert.deepStrictEqual(creditScopeParams(''), {});
    assert.strictEqual(
        creditRoute('process.priority', { priority: 'alta' }, ''),
        '/__route__/process.priority?priority=alta',
    );
});

test('uma chave de âmbito vazia não conta como estreitamento', () => {
    // `?consultant_ids=` chega de um ✕ mal feito ou de um formulário vazio.
    // Transportá-la faria o servidor ver `filled() === false` e o chip sumir,
    // mas o URL continuaria a parecer filtrado.
    assert.deepStrictEqual(creditScopeParams('?consultant_ids=&scope='), {});
});

test('nenhuma navegação da área de crédito volta a ser um route() nu', () => {
    // O helper só serve se for usado. Sem esta varredura, um destino novo
    // escrito com `route(...)` perdia o estreitamento outra vez e nada ficava
    // vermelho — foi assim que o menu lateral ficou com o defeito desde o #357
    // sem ninguém dar por isso.
    //
    // `process.create` fica de fora de propósito: criar um processo não é uma
    // lista, e levar-lhe um filtro não quer dizer nada.
    const NAVIGATION = /router\.visit\(\s*route\(\s*['"](process[^'"]*|processes)['"]/g;
    const ALLOWED = new Set(['process.create']);

    for (const file of [
        'resources/js/Pages/ProcessManagement/Index.jsx',
        'resources/js/Components/ProcessManagement/ProcessManagementSideMenu.jsx',
    ]) {
        const src = readFileSync(join(root, file), 'utf8');
        const bare = [...src.matchAll(NAVIGATION)]
            .map((m) => m[1])
            .filter((name) => !ALLOWED.has(name));

        assert.deepStrictEqual(
            bare,
            [],
            `${file}: ${bare.join(', ')} navega com route() nu — o estreitamento do URL atual perde-se no clique`,
        );
    }
});
