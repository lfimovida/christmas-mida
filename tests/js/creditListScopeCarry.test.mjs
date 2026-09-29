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
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, readdirSync } from 'node:fs';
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

    // E o chip TEM DE AS USAR.
    //
    // Tudo o que está acima mede a DERIVAÇÃO: que a `TEAM_KEYS` sai da
    // `CREDIT_SCOPE_KEYS`. Nada disso obriga o ✕ a chamar a `TEAM_KEYS` —
    // repor ali o literal `["consultant_ids", "team_roots"]`, que é a linha
    // exata de antes da correção, deixava a suite inteira verde com o ✕ outra
    // vez inerte no caminho do marcador.
    //
    // Ou seja: a rede escrita para segurar o bloqueante 1 tinha o defeito do
    // bloqueante 1 — media a constante e não o sítio que a consome. Uma
    // constante partilhada só vale enquanto for a que o código chama, e isso
    // não se lê da constante: lê-se da linha que a usa.
    assert.match(
        readFileSync(join(root, 'resources/js/Components/ProcessManagement/ActiveListFilters.jsx'), 'utf8'),
        /key:\s*TEAM_KEYS/,
        'o chip de equipa voltou a ter a sua própria lista de chaves em vez de usar a TEAM_KEYS — '
        + 'a derivação acima passa a medir uma constante que ninguém chama',
    );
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

test('nenhum destino de lista da área de crédito é construído com route() nu', () => {
    // O helper só serve se for usado, e a primeira versão desta varredura não
    // servia: lia DOIS ficheiros e casava UMA forma de chamada
    // (`router.visit(route(...))`). O revisor moveu uma navegação para
    // `const url = route(...); router.visit(url)` e ela passou — e essa forma
    // JÁ existia no repo em três sítios. Uma varredura por onde uma forma da
    // própria casa passa não é uma varredura.
    //
    // Por isso esta não olha para a FORMA da chamada mas para o DESTINO: seja
    // qual for a maneira de chamar, uma rota de lista de crédito tem de ser
    // construída pelo `creditRoute`. Atribuição a variável, ternário, template
    // string, `window.location.href` — todas caem na mesma rede, porque todas
    // têm de nomear a rota.
    //
    // E varre a PASTA, não uma lista de ficheiros: as cinco páginas de lista, o
    // detalhe e o Criar ficaram de fora da primeira versão por estarem fora da
    // lista, e era justamente nelas que estava o botão Voltar.
    const LIST_DESTINATIONS = new Set([
        'processes',
        'process.stage',
        'process.priority',
        'process.completed',
        'process.issuer',
        'process.credit-manager',
        'process.credit-manager.unassigned',
        // O detalhe entra porque é a ponte: sem o estreitamento no seu URL, o
        // Voltar lá de dentro não tem por onde o reconstruir.
        'process.detail',
    ]);

    // `process.create` não é uma lista — levar-lhe um filtro não quer dizer
    // nada. Tudo o resto (`process.update-*`, `process.docs.*`, …) são mutações
    // e nem sequer aparece nos destinos acima.
    const CALL = /\b([A-Za-z]*[Rr]oute)\(\s*(['"])([^'"]+)\2/g;

    const folders = [
        'resources/js/Pages/ProcessManagement',
        'resources/js/Components/ProcessManagement',
    ];

    const files = folders.flatMap((folder) =>
        readdirSync(join(root, folder), { recursive: true })
            .filter((name) => String(name).endsWith('.jsx'))
            .map((name) => join(folder, String(name))));

    assert.ok(files.length >= 8, `a varredura encontrou ${files.length} ficheiros: a descoberta partiu-se`);

    const offenders = [];
    let swept = 0;

    for (const file of files) {
        const src = readFileSync(join(root, file), 'utf8');

        for (const [, fn, , destination] of src.matchAll(CALL)) {
            if (!LIST_DESTINATIONS.has(destination)) continue;

            swept += 1;

            if (fn !== 'creditRoute') {
                offenders.push(`${file}: ${fn}('${destination}')`);
            }
        }
    }

    assert.deepStrictEqual(
        offenders,
        [],
        `destinos de lista construídos com route() nu — o estreitamento perde-se no clique:\n  ${offenders.join('\n  ')}`,
    );

    // Piso: sem isto, um erro na descoberta ou no regex deixava a rede verde
    // por cima de zero chamadas.
    assert.ok(swept >= 19, `esperadas pelo menos 19 construções de destino de lista, vistas ${swept}`);
});
