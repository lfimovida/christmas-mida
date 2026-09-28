// LF-100298 — inventário dos elementos `position: fixed` ancorados ao fundo.
//
// O avisoCookiesFixosAoFundo.test.mjs prova, num browser, que a regra
// partilhada (`lf-lift-above-cookies` em resources/css/app.css) levanta um
// elemento acima do aviso de cookies. Não prova que os elementos a USAM: um
// botão novo escrito com `fixed bottom-6`, ou com um `bottom` inline, volta a
// ficar por baixo do aviso e todos os testes continuam verdes. Este teste lê
// o código-fonte e recusa esses casos.
//
// LF-100335 — a primeira versão lia UMA string de classes de cada vez. Por
// isso `cn('fixed', 'bottom-4')`, `clsx(...)` ou um template com o `bottom-*`
// numa expressão passavam: o `fixed` e o `bottom-4` estavam em strings
// diferentes. E um uso novo da classe de levantamento sem declarar
// `--lf-lift-base` ficava a 0 px do fundo sem ninguém dar por isso. Agora o
// ficheiro é partido em tokens (strings, templates, comentários, expressões
// regulares) e a unidade de análise é a EXPRESSÃO a que a string pertence:
//   1. a tag JSX de abertura que a contém (`<div className=… style=…>`) — é aí
//      que o `style` com o `bottom` ou o `--lf-lift-base` aparece;
//   2. senão, a chamada `cn(`/`clsx(`/`classNames(`/`twMerge(`/`twJoin(`/`cva(`
//      mais exterior que a contém (ex.: `const c = cn('fixed', 'bottom-4')`);
//   3. senão, o template mais exterior; senão, a própria string.
// Todas as classes de todas as strings da unidade contam juntas.
//
// O que conta como «fixo ao fundo»: uma unidade com a classe `fixed` e
//   - uma classe `bottom-*` (com ou sem prefixo responsivo, ex.: `sm:bottom-4`),
//   - ou um `bottom:` inline (era assim o botão da Mida),
//   - ou a própria classe de levantamento.
// `inset-0` (sobreposições de ecrã inteiro) não entra: não estão ancoradas ao
// fundo, estão em toda a janela. Qualquer unidade com a classe de levantamento
// entra, com ou sem `fixed`.
//
// O que se exige: a classe de levantamento, SEM `bottom` próprio, e COM a
// distância base declarada na mesma unidade — `--lf-lift-base` num `style` ou
// numa classe arbitrária `[--lf-lift-base:…]`. Mesmo quando a base é 0:
// escrever `"--lf-lift-base": "0px"` é a prova de que alguém decidiu a
// distância; a ausência é indistinguível de a ter esquecido.
//
// O que a guarda apanha (cada forma tem um caso sintético em CASOS):
//   `cn`/`clsx`/`twMerge`/`twJoin`/`classNames`/`cva` com as classes em
//   argumentos separados ou condicionais; `clsx({ fixed: x, 'bottom-4': y })`;
//   templates, incluindo `bottom-${n}` (o prefixo `bottom-` basta);
//   variantes (`md:fixed`, `!fixed`, `sm:bottom-4`); `bottom:`/`insetBlockEnd:`
//   inline com ou sem espaço; classes passadas por prop a um componente
//   (`<Botao className="fixed bottom-4" />` é visto onde está escrito).
// O que a guarda NÃO apanha:
//   - classes guardadas numa variável e aplicadas noutra linha
//     (`const c = cn(…)` e depois `<div className={c} style=…>`) são
//     analisadas na chamada, onde o `style` não está: dá vermelho a mais, não a
//     menos — escreve-as no próprio elemento;
//   - `fixed` e `bottom` montados em runtime (`'fix' + 'ed'`, `bottom-${lado}`
//     sem o prefixo literal, classes vindas da base de dados);
//   - elementos fixos desenhados por bibliotecas (o Toaster da Sonner, em
//     app.jsx): esses são posicionados em resources/css/app.css e têm teste
//     próprio (cantoInferiorDireito, PR #392);
//   - `sticky bottom-*` e painéis de altura inteira (`inset-y-0`), que não
//     estão ancorados ao fundo da janela;
//   - CSS em ficheiros .css ou em templates de `<style>` (ex.: o PDF de
//     impressão em ProcessManagement/Detail.jsx).
//
// Correr: `node --test tests/js/fixosAoFundoInventario.test.mjs`
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources', 'js');

// Ficheiros que podem ter um elemento fixo ao fundo fora da regra, e porquê.
const PERMITIDOS = new Map([
    // O próprio aviso é fixo ao fundo — é ele que os outros têm de evitar.
    ['resources/js/Components/CookieConsent/CookieConsentBanner.jsx', 'é o aviso'],
    // O `cva` da Sheet (shadcn) tem uma variante `side: bottom` com `bottom-0`.
    // Ninguém a usa; o teste «ninguém abre a Sheet pelo fundo» mais abaixo
    // fica vermelho no dia em que alguém a usar, e aí a variante tem de passar
    // a usar a regra.
    ['resources/js/Components/ui/sheet.jsx', 'variante bottom sem uso'],
]);

const LIFT = 'lf-lift-above-cookies';
// O nome da variável vem da regra em resources/css/app.css (LF-100298).
const BASE = '--lf-lift-base';

const HELPERS = /\b(?:cn|clsx|classNames|classnames|twMerge|twJoin|cva)\s*\($/;

function ficheiros() {
    return readdirSync(jsRoot, { withFileTypes: true, recursive: true })
        .filter((e) => e.isFile() && /\.(jsx?|tsx?)$/.test(e.name))
        .map((e) => join(e.parentPath ?? e.path, e.name));
}

// ------------------------------------------------------------------ lexer
//
// Devolve as strings do ficheiro ({ inicio, fim, texto, template }) e uma
// cópia do código com o conteúdo das strings, templates e comentários trocado
// por espaços (mesmo comprimento, mesmas quebras de linha). É nessa cópia que
// se contam parênteses, chavetas e tags sem tropeçar num `)` dentro de uma
// string. `ok` diz se o ficheiro terminou em código — um lexer que se perdeu
// num template acaba noutro estado, e isso tem de ser vermelho, não silêncio.
const REGEX_ANTES = new Set(['', '(', ',', '=', ':', '[', '!', '&', '|', '?', '{', '}', ';', '+', '-', '*', '%', '<', '>', '~', '^']);
const REGEX_PALAVRAS = /(?:^|[^\w$])(?:return|typeof|case|do|else|in|of|void|yield|await)$/;

export function lexer(fonte) {
    const n = fonte.length;
    const codigo = fonte.split('');
    const strings = [];
    const pilha = []; // templates abertos: { inicio, partes, expr, chavetas }
    let i = 0;
    let ultimo = ''; // último carácter significativo em código

    const apagar = (a, b) => {
        for (let k = a; k < Math.min(b, n); k++) if (codigo[k] !== '\n') codigo[k] = ' ';
    };

    while (i < n) {
        const topo = pilha[pilha.length - 1];
        const c = fonte[i];

        // Dentro da parte estática de um template.
        if (topo && !topo.expr) {
            if (c === '\\') { apagar(i, i + 2); i += 2; continue; }
            if (c === '`') {
                apagar(i, i + 1);
                pilha.pop();
                strings.push({ inicio: topo.inicio, fim: i + 1, texto: topo.partes.join(' '), template: true });
                i += 1;
                ultimo = '`';
                continue;
            }
            if (c === '$' && fonte[i + 1] === '{') {
                topo.expr = true;
                topo.chavetas = 0;
                topo.partes.push('');
                apagar(i, i + 2);
                i += 2;
                ultimo = '{';
                continue;
            }
            topo.partes[topo.partes.length - 1] += c;
            apagar(i, i + 1);
            i += 1;
            continue;
        }

        const d = fonte[i + 1];

        if (c === '/' && d === '/') {
            const fim = fonte.indexOf('\n', i);
            const f = fim === -1 ? n : fim;
            apagar(i, f);
            i = f;
            continue;
        }
        if (c === '/' && d === '*') {
            const fim = fonte.indexOf('*/', i + 2);
            const f = fim === -1 ? n : fim + 2;
            apagar(i, f);
            i = f;
            continue;
        }
        if (c === '"' || c === "'") {
            // Uma string sem fecho acaba na quebra de linha: um apóstrofo em
            // texto JSX («d'água») estraga no máximo uma linha.
            let j = i + 1;
            while (j < n && fonte[j] !== c && fonte[j] !== '\n') j += fonte[j] === '\\' ? 2 : 1;
            const fim = Math.min(j + 1, n);
            strings.push({ inicio: i, fim, texto: fonte.slice(i + 1, j), template: false });
            apagar(i + 1, j);
            i = fim;
            ultimo = c;
            continue;
        }
        if (c === '`') {
            pilha.push({ inicio: i, partes: [''], expr: false, chavetas: 0 });
            apagar(i, i + 1);
            i += 1;
            continue;
        }
        if (c === '/') {
            const antes = fonte.slice(Math.max(0, i - 12), i).trimEnd();
            if (REGEX_ANTES.has(ultimo) || REGEX_PALAVRAS.test(antes)) {
                // Expressão regular literal: até à `/` não escapada fora de `[...]`.
                let j = i + 1;
                let classe = false;
                while (j < n && fonte[j] !== '\n') {
                    const x = fonte[j];
                    if (x === '\\') { j += 2; continue; }
                    if (x === '[') classe = true;
                    else if (x === ']') classe = false;
                    else if (x === '/' && !classe) break;
                    j += 1;
                }
                if (fonte[j] === '/' && j > i + 1) {
                    apagar(i + 1, j);
                    i = j + 1;
                    ultimo = 'r';
                    continue;
                }
                // Não fechou na linha: era uma divisão (ou `</tag>` em JSX).
            }
        }

        if (topo && topo.expr) {
            if (c === '{') topo.chavetas += 1;
            if (c === '}') {
                if (topo.chavetas === 0) {
                    topo.expr = false;
                    apagar(i, i + 1);
                    i += 1;
                    continue;
                }
                topo.chavetas -= 1;
            }
        }

        if (!/\s/.test(c)) ultimo = c;
        i += 1;
    }

    return { strings, codigo: codigo.join(''), ok: pilha.length === 0 };
}

// ------------------------------------------------------------ unidades

const tokens = (texto) => texto.split(/[\s'"`{}$?]+/).filter(Boolean);
// Com ou sem variantes (`md:fixed`, `max-sm:fixed`, `[&.x]:fixed`) e com ou
// sem `!` (important): um `fixed` só em telemóvel também fica por baixo do
// aviso em telemóvel.
const FIXED = (t) => /^(?:[^\s:]+:)*!?fixed$/.test(t);
// `bottom-full` e `bottom-auto` não ancoram ao fundo da janela (o primeiro
// põe o elemento ACIMA da referência — é o calendário do DateRangePicker em
// desktop, que nem é `fixed` nesse ramo).
const BOTTOM_QUALQUER = (t) => /^(?:[^\s:]+:)*!?-?bottom-/.test(t);
const BOTTOM = (t) => BOTTOM_QUALQUER(t) && !/bottom-(?:full|auto)$/.test(t);
// A base: a chave `"--lf-lift-base"` de um `style`, ou a classe arbitrária
// `[--lf-lift-base:…]`. Só conta dentro de uma string — num comentário, ou
// solta no código, não declara nada.
const DECLARA_BASE = (texto) => texto.trim() === BASE || tokens(texto).some((t) => /^(?:[^\s:]+:)*\[/.test(t) && t.includes(`[${BASE}:`));
// `clsx({ fixed: aberto, 'bottom-4': true })` — a chave `fixed` sem aspas não
// é uma string, por isso procura-se na cópia do código.
const FIXED_CHAVE = /[{,]\s*fixed\s*:/;

// Tags JSX de abertura: `<Nome` onde o `<` não é uma comparação (o carácter
// significativo anterior não é um identificador, `)` ou `]`, salvo `return`).
// O fim é o primeiro `>` fora de chavetas que não pertence a `=>`.
function tagsJsx(codigo) {
    const tags = [];
    for (const m of codigo.matchAll(/<([A-Za-z][\w.]*)/g)) {
        const antes = codigo.slice(0, m.index).trimEnd();
        const p = antes[antes.length - 1] ?? '';
        if (/[\w$)\]]/.test(p) && !/(?:^|[^\w$])return$/.test(antes)) continue;
        let prof = 0;
        let j = m.index + m[0].length;
        let fim = -1;
        for (; j < codigo.length; j++) {
            const x = codigo[j];
            if (x === '{') prof += 1;
            else if (x === '}') prof -= 1;
            else if (prof === 0 && x === '>' && codigo[j - 1] !== '=') { fim = j + 1; break; }
            else if (prof === 0 && x === '<') break; // não era uma tag
        }
        if (fim !== -1) tags.push([m.index, fim]);
    }
    return tags;
}

// Chamadas aos helpers de classes: do nome ao `)` que fecha.
function chamadasHelper(codigo) {
    const chamadas = [];
    for (let i = 0; i < codigo.length; i++) {
        if (codigo[i] !== '(') continue;
        const m = codigo.slice(Math.max(0, i - 20), i + 1).match(HELPERS);
        if (!m) continue;
        let prof = 0;
        let j = i;
        for (; j < codigo.length; j++) {
            if (codigo[j] === '(') prof += 1;
            else if (codigo[j] === ')' && --prof === 0) break;
        }
        chamadas.push([i + 1 - m[0].length, j + 1]);
    }
    return chamadas;
}

const contem = ([a, b], pos) => a <= pos && pos < b;
const tamanho = ([a, b]) => b - a;
const interior = (ranges, pos) => ranges.filter((r) => contem(r, pos)).sort((x, y) => tamanho(x) - tamanho(y))[0];
const exterior = (ranges, pos) => ranges.filter((r) => contem(r, pos)).sort((x, y) => tamanho(y) - tamanho(x))[0];

export function varrerFonte(rel, fonte) {
    const { strings, codigo, ok } = lexer(fonte);
    const tags = tagsJsx(codigo);
    const chamadas = chamadasHelper(codigo);
    const templates = strings.filter((s) => s.template).map((s) => [s.inicio, s.fim]);

    const unidades = new Map();
    for (const s of strings) {
        if (!tokens(s.texto).some((x) => FIXED(x) || x === LIFT)) continue;
        const r =
            interior(tags, s.inicio) ?? exterior(chamadas, s.inicio) ?? exterior(templates, s.inicio) ?? [s.inicio, s.fim];
        unidades.set(`${r[0]}:${r[1]}`, r);
    }
    for (const c of chamadas) {
        if (!FIXED_CHAVE.test(codigo.slice(c[0], c[1]))) continue;
        const r = interior(tags, c[0]) ?? exterior(chamadas, c[0]);
        unidades.set(`${r[0]}:${r[1]}`, r);
    }

    const achados = [];
    for (const [a, b] of unidades.values()) {
        const classes = strings.filter((s) => s.inicio >= a && s.fim <= b).flatMap((s) => tokens(s.texto));
        const bruto = fonte.slice(a, b);
        const semComentarios = codigo.slice(a, b);
        const doUnidade = strings.filter((s) => s.inicio >= a && s.fim <= b);
        const fixed = classes.some(FIXED) || FIXED_CHAVE.test(semComentarios);
        const usaRegra = classes.includes(LIFT);
        // `bottom:` como chave de objecto (style inline), com ou sem aspas e
        // com ou sem espaço (`bottom:0` também). `insetBlockEnd` é o mesmo.
        const bottomInline =
            /(?:^|[\s{,])["']?(?:bottom|insetBlockEnd|inset-block-end)["']?\s*:(?!:)/.test(bruto);
        // Com a regra, QUALQUER bottom-* (também full/auto) anula o levantamento.
        const bottomProprio = classes.some(usaRegra ? BOTTOM_QUALQUER : BOTTOM) || bottomInline;
        const base = usaRegra && doUnidade.some((s) => DECLARA_BASE(s.texto));

        if ((fixed && bottomProprio) || usaRegra) {
            achados.push({ rel, linha: fonte.slice(0, a).split('\n').length, fixed, usaRegra, bottomProprio, base });
        }
    }

    return { achados, lexerOk: ok };
}

function varrer() {
    const achados = [];
    const perdidos = [];
    for (const ficheiro of ficheiros()) {
        const rel = relative(root, ficheiro).split('\\').join('/');
        const r = varrerFonte(rel, readFileSync(ficheiro, 'utf8'));
        achados.push(...r.achados);
        if (!r.lexerOk) perdidos.push(rel);
    }
    return { achados, perdidos };
}

export function problemas(achados) {
    return achados
        .filter((a) => !PERMITIDOS.has(a.rel))
        .filter((a) => !a.usaRegra || a.bottomProprio || !a.base)
        .map((a) => {
            const porque = !a.usaRegra
                ? `sem a classe ${LIFT}`
                : a.bottomProprio
                  ? 'usa a regra mas também fixa o seu próprio bottom'
                  : `usa a regra sem declarar ${BASE}`;
            return `${a.rel}:${a.linha} (${porque})`;
        });
}

const { achados, perdidos } = varrer();

test('o lexer percorre todos os ficheiros até ao fim em código', () => {
    // Um template mal fechado deixaria o resto do ficheiro «dentro de uma
    // string» — e um elemento fixo lá dentro deixava de ser visto.
    assert.ok(ficheiros().length > 50, 'a pasta resources/js foi lida');
    assert.deepEqual(perdidos, []);
});

test('o inventário vê os elementos fixos ao fundo que existem', () => {
    // Âncora positiva: se a varredura não visse nada, tudo o resto passava.
    // O aviso (fixed inset-x-0 bottom-0) e os quatro que usam a regra têm de
    // aparecer — Mida, WhatsApp, e as duas barras «Guardar» — com a base.
    const vistos = achados.map((a) => a.rel);
    assert.ok(vistos.includes('resources/js/Components/CookieConsent/CookieConsentBanner.jsx'), 'o aviso é visto');
    for (const f of [
        'resources/js/Components/Mida/MidaWidget.jsx',
        'resources/js/Pages/Welcome.jsx',
        'resources/js/Pages/Admin/EmailSettings.jsx',
        'resources/js/Pages/Admin/CommissionSettings.jsx',
    ]) {
        assert.ok(
            achados.some((a) => a.rel === f && a.usaRegra && a.base),
            `${f}: o elemento fixo ao fundo tem de usar a classe ${LIFT} com ${BASE}`,
        );
    }
});

// Cada forma que a primeira versão não via, escrita como fonte sintética. Os
// casos correctos (vistos E aceites) vêm antes dos defeitos.
const CASOS = [
    ['correcto: classe + base no style', `<a className="fixed ${LIFT} right-6" style={{ "${BASE}": "5rem" }}>x</a>`, 1, []],
    ['correcto: cn() + base arbitrária', `<div className={cn('fixed', '${LIFT}', '[${BASE}:1rem]')} />`, 1, []],
    ['cn() com bottom-*', `<div className={cn('fixed', 'bottom-4')} />`, 1, ['sem a classe']],
    ['clsx() com bottom-* condicional', `<div className={clsx("fixed z-40", open && "sm:bottom-6")} />`, 1, ['sem a classe']],
    ['template com bottom-* numa expressão', "<div className={`fixed ${open ? 'bottom-4' : ''} z-50`} />", 1, ['sem a classe']],
    ['cn() fora do JSX', `const c = cn('fixed', 'bottom-4');`, 1, ['sem a classe']],
    ['bottom inline', `<div className="fixed right-4" style={{ bottom: 20 }} />`, 1, ['sem a classe']],
    ['classe sem base', `<div className={cn('fixed', '${LIFT}', 'left-0')} />`, 1, [`sem declarar ${BASE}`]],
    ['classe + bottom-* no mesmo cn()', `<div className={cn('fixed', '${LIFT}', 'bottom-2')} style={{ "${BASE}": "0px" }} />`, 1, ['próprio bottom']],
    ['ecrã inteiro não conta', `<div className={cn('fixed', 'inset-0')} />`, 0, []],
    // Revisão do #393: formas que a versão por tokens ainda não via.
    ['variante responsiva md:fixed', `<div className="md:fixed md:bottom-4" />`, 1, ['sem a classe']],
    ['important !fixed', `<div className="!fixed !bottom-4" />`, 1, ['sem a classe']],
    ['bottom:0 inline sem espaço', `<div style={{ position: 'fixed', bottom:0 }} />`, 1, ['sem a classe']],
    ['clsx() com a chave fixed sem aspas', `<div className={clsx({ fixed: open, 'bottom-4': true })} />`, 1, ['sem a classe']],
    ['base só num comentário', `<div className="fixed ${LIFT}" /* ${BASE} */ />`, 1, [`sem declarar ${BASE}`]],
    ['classe + bottom-full', `<div className="fixed ${LIFT} bottom-full" style={{ "${BASE}": "0px" }} />`, 1, ['próprio bottom']],
    // E o que NÃO pode contar (falsos positivos).
    ['fixed num comentário', `// fixed bottom-4\n/* className="fixed bottom-4" */\n<div>{/* fixed bottom-4 */}</div>`, 0, []],
    ['fixed-width, toFixed e texto', `<p className="fixed-width bottom-4">{n.toFixed(2)} fixed bottom-4 fixo</p>`, 0, []],
    ['cn(isFixed && fixed) sem bottom', `<div className={cn(isFixed && 'fixed', 'top-0')} />`, 0, []],
];

for (const [nome, fonte, vistos, esperado] of CASOS) {
    test(`forma sintética: ${nome}`, () => {
        const r = varrerFonte('sintetico.jsx', fonte);
        assert.ok(r.lexerOk, 'o lexer terminou em código');
        assert.equal(r.achados.length, vistos, 'número de elementos fixos ao fundo vistos');
        const p = problemas(r.achados);
        assert.equal(p.length, esperado.length, p.join('; '));
        esperado.forEach((frag, k) => assert.ok(p[k].includes(frag), `${p[k]} devia dizer «${frag}»`));
    });
}

test('ninguém abre a Sheet pelo fundo (é o que permite o sheet.jsx acima)', () => {
    const usos = [];
    const pelFundo = [];
    const naoLidas = [];
    for (const ficheiro of ficheiros()) {
        const rel = relative(root, ficheiro).split('\\').join('/');
        const fonte = readFileSync(ficheiro, 'utf8');
        const { codigo } = lexer(fonte);
        // Todas as `<SheetContent` escritas em código (não em comentários nem
        // strings) têm de ser lidas como tags — senão o `side` delas não é visto.
        const escritas = (codigo.match(/<SheetContent\b/g) ?? []).length;
        const lidas = tagsJsx(codigo).filter(([a, b]) => /^<SheetContent\b/.test(codigo.slice(a, b))).length;
        if (escritas !== lidas) naoLidas.push(`${rel}: ${escritas} escritas, ${lidas} lidas`);
        for (const [a, b] of tagsJsx(codigo)) {
            if (!/^<SheetContent\b/.test(codigo.slice(a, b))) continue;
            usos.push(rel);
            if (/\bside\s*=\s*\{?\s*["'`]bottom["'`]/.test(fonte.slice(a, b))) pelFundo.push(rel);
        }
    }
    // Âncora positiva: a Sheet da Mida é vista, e cada `<SheetContent` escrita
    // é lida como tag (invariante — o número de Sheets muda com o código: o
    // #390 apagou três).
    assert.ok(usos.includes('resources/js/Components/Mida/MidaWidget.jsx'), 'a Sheet da Mida é vista');
    assert.deepEqual(naoLidas, [], 'todas as <SheetContent> escritas são lidas como tags');
    assert.deepEqual(pelFundo, [], 'uma Sheet aberta pelo fundo fica por baixo do aviso: a variante bottom do sheet.jsx tem de usar a regra');
});

test('nenhum elemento fixo ao fundo fica fora da regra partilhada', () => {
    assert.deepEqual(
        problemas(achados),
        [],
        `elementos fixos ao fundo por baixo do aviso de cookies — usa a classe ${LIFT} e declara a distância ` +
            `em ${BASE} (ver resources/css/app.css, LF-100298), sem bottom-* nem bottom inline`,
    );
});
