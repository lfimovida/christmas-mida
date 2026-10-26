// LF-100173 + LF-100300 — guarda de código-fonte: NADA em resources/js chama
// `console.log`/`debug`/`info`/`table`/`dir`.
//
//   npm run test:js
//
// PORQUE EXISTE. Um `console.log` parece uma coisa local — a consola é a
// máquina de quem usa a página, ninguém a lê. Não é bem assim aqui: o
// `resources/js/app.jsx` faz `Sentry.init({...})` SEM `defaultIntegrations:
// false`, e a lista de integrações por omissão do `@sentry/react` 7.x inclui o
// `breadcrumbsIntegration()`, que tem `console: true` por omissão
// (node_modules/@sentry/browser/cjs/integrations/breadcrumbs.js). Cada chamada
// à consola passa portanto a *breadcrumb* e viaja, agarrada ao evento seguinte,
// até ao GlitchTip. O `message` do breadcrumb é `String(valor)` (um objeto vira
// "[object Object]"), mas o `data.arguments` leva os argumentos em bruto,
// normalizados até profundidade 3. O que estava escrito como depuração passa a
// ser dado guardado noutro sistema, com outra população de acessos e outra
// retenção.
//
// HISTÓRIA. O PR #364 (LF-100173) fechou os fluxos PÚBLICOS: os simuladores
// tinham um `console.log(formData)` no submit. A guarda nasceu estreita porque
// o backoffice tinha ~21 chamadas e uma rede larga vermelha seria desligada.
// O LF-100300 tirou essas chamadas na origem — entre elas o registo de comissão
// inteiro despejado em cada render (pdfGeneratorSingle.jsx, apagado depois
// como código morto no LF-100333) e dois
// `console.log(error)` de axios, cujo objeto de erro transporta `config.data`
// (o corpo do pedido) — e só DEPOIS alargou a guarda a resources/js inteiro.
//
// O QUE ISTO APANHA. A categoria inteira: não há maneira fiável de distinguir
// na fonte «este log leva um objeto com dados pessoais» de «este log leva uma
// string». É o corte que se consegue manter honesto.
//
// O QUE FICA DE FORA, DE PROPÓSITO. `console.error` e `console.warn`
// continuam permitidos: são relato genuíno de falha e trocá-los por silêncio
// custava diagnóstico. ATENÇÃO: também eles viram breadcrumbs. Não passar
// objetos de erro do axios nem estado de formulários — só a mensagem.
//
// SEGUNDA REGRA (LF-100321). O parágrafo acima era só um aviso, e havia 76
// `console.error`/`warn` a passar o objeto de erro inteiro — os de axios levam
// `config.data` (o corpo do pedido) e `response.data`. Agora é regra: um
// argumento de `console.error`/`warn` que seja um identificador de erro cru
// (`error`, `err`, `e`, `ex`, `errors`, `response`, `saveError`, `axiosError`…)
// ou uma expressão que acabe em `.response`, `.config` ou `.request` fica
// vermelho. Passa: texto, `error?.message`, `error?.response?.status`,
// `Object.keys(errors).join(', ')` (só os nomes dos campos de um erro Inertia).
// Também sem lista de exceções.
//
// EXCEÇÕES: nenhuma. Não há lista de exceções de propósito — no LF-100300 as
// 22 chamadas saíram todas (ou passaram a `console.warn` só com texto, no
// fetchWithCsrfRetry.js). Se um dia uma tiver mesmo de ficar, acrescentar uma
// lista explícita {caminho, chamada, razão} e um teste que falhe quando a
// exceção deixar de corresponder a código real.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join, dirname, relative, sep } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const JS_ROOT = join(ROOT, "resources", "js");

// `log`, `debug` e `info` são as três que se usam para depurar. `table`/`dir`
// entram também porque só existem para despejar objetos.
const PROIBIDAS = /\bconsole\s*\.\s*(log|debug|info|table|dir)\s*\(/;

function ficheirosJs(dir) {
    const out = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name);
        if (entry.isDirectory()) out.push(...ficheirosJs(full));
        else if (/\.(js|jsx|mjs|ts|tsx)$/.test(entry.name)) out.push(full);
    }
    return out;
}

/**
 * Linhas de comentário não contam — este próprio ficheiro fala de
 * `console.log` a toda a hora, e um comentário a explicar a regra não pode
 * acender a regra. Só se ignoram linhas cujo início é `//`, `*` ou `/*`, que é
 * o suficiente para comentários e demasiado pouco para esconder código a sério.
 * Código comentado dentro de `{/* ... *\/}` em JSX continua a contar: foi o
 * caso do CalendarDisplay.jsx, corrigido no próprio comentário.
 *
 * Uma linha que começa num comentário de bloco mas o FECHA (`*\/ console.log(x)`
 * ou `/* nota *\/ console.log(x)`) tem código depois do fecho: esse resto conta.
 * Sem isto, a regra «começa por `*`» escondia código real (revisão do #375).
 */
function codigoDaLinha(linha) {
    if (/^\s*\/\//.test(linha)) return "";
    if (/^\s*(\/\*|\*)/.test(linha)) {
        const fecho = linha.lastIndexOf("*/");
        return fecho === -1 ? "" : codigoDaLinha(linha.slice(fecho + 2));
    }
    return linha;
}

const relJs = (f) => relative(JS_ROOT, f).split(sep).join("/");

function ofensas(ficheiro) {
    return readFileSync(ficheiro, "utf8")
        .split("\n")
        .map((linha, i) => ({ linha, n: i + 1 }))
        .filter(({ linha }) => PROIBIDAS.test(codigoDaLinha(linha)))
        .map(({ linha, n }) => `${relative(ROOT, ficheiro)}:${n}: ${linha.trim()}`);
}

const vigiados = ficheirosJs(JS_ROOT);
const vigiadosRel = new Set(vigiados.map(relJs));

// A guarda tem de falhar quando deixa de ver a superfície que diz vigiar. Sem
// isto, um `mv` de resources/js deixava a lista vazia e o teste passava a verde
// a afirmar coisa nenhuma — o defeito do [[LF-100279]] visto do lado do
// assunto em vez do lado do corredor. As âncoras cobrem os dois lados: os
// fluxos públicos do #364 e os ficheiros do backoffice limpos no LF-100300.
test("a guarda está mesmo a ler resources/js inteiro, público e backoffice", () => {
    assert.ok(vigiados.length >= 500, `esperava centenas de ficheiros em resources/js, vi ${vigiados.length}`);
    for (const ancora of [
        "Components/Simulator/SimulatorHealth.jsx",
        "Components/Simulator/SimulatorVH.jsx",
        "Pages/Recrutamento.jsx",
        "Pages/PropertyDetails.jsx",
        "Components/Comissoes/pdfGenerator.jsx",
        "Components/Comissoes/viewMoreCommission.jsx",
        "services/comissions-group/create-comission-group.js",
        "Pages/Academy/Quizzes/Results.jsx",
        "Pages/Proposal/BusinessSector.jsx",
        "lib/fetchWithCsrfRetry.js",
        // LF-100333: pdfGeneratorSingle.jsx, get-all-comission-group.js e
        // SelectCreator.jsx eram âncoras mas eram código morto e saíram; as
        // âncoras passaram para o vizinho vivo de cada um (o PDF de comissão
        // que a app gera, o serviço de grupos que o ComissaoMonth ainda
        // importa, e a página onde a escolha do criador vive hoje).
        // LF-100357: services/comissions/get-all-comissions.js (sem importadores)
        // saiu e a âncora passou para o «ver mais» que os ecrãs de comissões montam.
    ]) {
        assert.ok(vigiadosRel.has(ancora), `${ancora} saiu da superfície vigiada — se mudou de sítio, corrigir o caminho aqui`);
    }
});

test("nenhum ficheiro de resources/js chama console.log/debug/info/table/dir", () => {
    const encontradas = vigiados.flatMap(ofensas);
    assert.deepEqual(
        encontradas,
        [],
        "Estas chamadas viram breadcrumbs do GlitchTip e levam com elas o que lhes passarem:\n  "
            + encontradas.join("\n  ")
            + "\n\nApagar a chamada. Se for mesmo relato de falha, usar console.error/warn e"
            + "\npassar só a mensagem — nunca o objeto do formulário, a resposta da API nem"
            + "\no erro do axios (leva config.data, o corpo do pedido)."
    );
});

// O contrário da guarda: provar que console.error/warn NÃO são apanhados, senão
// a primeira pessoa que precisar de relatar uma falha desliga o teste inteiro.
test("console.error e console.warn continuam permitidos", () => {
    assert.equal(PROIBIDAS.test('console.error("Simulation error:", error);'), false);
    assert.equal(PROIBIDAS.test('console.warn("No profession code provided");'), false);
    assert.equal(PROIBIDAS.test("console.log(formData);"), true);
    assert.equal(PROIBIDAS.test("console . log ( formData )"), true);
});

// Os dois lados da regra dos comentários, com a linha inteira como o `ofensas`
// a vê. Âncora positiva primeiro: código real, e código depois de um `*/`, TÊM
// de ser apanhados; só depois, que um comentário a falar da regra não acende.
test("comentários não contam, mas código depois de um fecho de bloco conta", () => {
    const apanha = (l) => PROIBIDAS.test(codigoDaLinha(l));
    assert.equal(apanha("console.log(policyData);"), true);
    assert.equal(apanha(" */ console.log(policyData);"), true);
    assert.equal(apanha("/* nota */ console.log(policyData);"), true);
    assert.equal(apanha("{/* console.log(date) */}"), true); // JSX comentado conta (ver CalendarDisplay.jsx)
    assert.equal(apanha("// console.log(policyData);"), false);
    assert.equal(apanha("/* console.log(policyData) */"), false);
    assert.equal(apanha(" * não usar console.log(formData) aqui"), false);
    assert.equal(apanha("/* nota */ // console.log(policyData);"), false);
});

// ── Segunda regra: console.error/warn só com texto (LF-100321) ─────────────

// Identificadores que, por convenção deste código, seguram um erro ou uma
// resposta inteira. O sufixo apanha `saveError`, `axiosError`, `apiResponse`.
// Revisão do #389: `isError`/`hasError`/`showError`… são booleanos, não erros —
// ficavam vermelhos à toa (falso positivo medido); o prefixo tira-os.
const NOME_ERRO = /^(e|ex|exc|err|errs|error|errors|exception|reason|res|resp|response|[A-Za-z_$][\w$]*(Error|Err|Exception|Response))$/;
const BOOLEANO = /^(is|has|show|should|did|was|had)[A-Z]/;
const ERRO_CRU = { test: (a) => NOME_ERRO.test(a) && !BOOLEANO.test(a) };
// Membros do erro do axios que levam o pedido e a resposta completos.
const MEMBRO_PERIGOSO = /(\?\.|\.)\s*(response|config|request)$/;

/**
 * Devolve os argumentos de cada `console.error(`/`console.warn(` do texto,
 * como strings, com o número da linha onde a chamada começa. Equilibra
 * parênteses e salta strings (', ", `) para aguentar chamadas em várias linhas
 * e mensagens com vírgulas ou parênteses lá dentro.
 */
function chamadasErroWarn(texto) {
    const out = [];
    const re = /\bconsole\s*\.\s*(error|warn)\s*\(/g;
    let m;
    while ((m = re.exec(texto))) {
        let i = re.lastIndex, nivel = 1, atual = "";
        const args = [];
        while (i < texto.length && nivel > 0) {
            const c = texto[i];
            if (c === "'" || c === '"' || c === "`") {
                let j = i + 1;
                while (j < texto.length && texto[j] !== c) j += texto[j] === "\\" ? 2 : 1;
                atual += texto.slice(i, j + 1);
                i = j + 1;
                continue;
            }
            if ("([{".includes(c)) nivel++;
            if (")]}".includes(c)) nivel--;
            if (nivel === 0) break;
            if (c === "," && nivel === 1) { args.push(atual.trim()); atual = ""; }
            else atual += c;
            i++;
        }
        if (atual.trim()) args.push(atual.trim());
        out.push({ linha: texto.slice(0, m.index).split("\n").length, args, fonte: texto.slice(m.index, i + 1) });
    }
    return out;
}

/**
 * Revisão do #389: a regra só olhava para o argumento INTEIRO. Deixava passar
 * o próprio corpo que o LF-100321 descreve — `error.response.data`,
 * `err.config.data` — e o erro embrulhado: `{ error }`, `[err]`,
 * `JSON.stringify(error)` (o AxiosError tem `toJSON()` com o `config`),
 * `err.toJSON()`. Medido: 9 de 11 formas perigosas passavam. Agora, além do
 * argumento cru:
 *   (a) uma cadeia que passe por `.response`/`.config`/`.request` só passa se
 *       acabar num escalar: `status`, `statusText`, `message`, `code`, `name`,
 *       `length` (`error?.response?.status` passa; `…response.data` não);
 *   (b) um identificador de erro usado cru (sem `.membro` a seguir) dentro de
 *       um literal `{…}`/`[…]` ou de `JSON.stringify(…)` é vermelho;
 *   (c) `.toJSON(` em qualquer argumento é vermelho.
 * Texto entre aspas não conta; num template, só as expressões `${…}` contam.
 * `String(err)` passa de propósito: dá «AxiosError: Request failed with status
 * code 500» — o mesmo que `.message` com o nome da classe.
 */
const TERMINAL_ESCALAR = new Set(["status", "statusText", "message", "code", "name", "length"]);

function semTexto(a) {
    let out = "";
    for (let i = 0; i < a.length; ) {
        const c = a[i];
        if (c === "'" || c === '"') {
            let j = i + 1;
            while (j < a.length && a[j] !== c) j += a[j] === "\\" ? 2 : 1;
            out += "''";
            i = j + 1;
        } else if (c === "`") {
            let j = i + 1;
            const exprs = [];
            while (j < a.length && a[j] !== "`") {
                if (a[j] === "\\") { j += 2; continue; }
                if (a[j] === "$" && a[j + 1] === "{") {
                    let k = j + 2, nivel = 1;
                    while (k < a.length && nivel > 0) {
                        if (a[k] === "{") nivel++;
                        if (a[k] === "}") nivel--;
                        k++;
                    }
                    exprs.push(a.slice(j + 2, k - 1));
                    j = k;
                    continue;
                }
                j++;
            }
            out += exprs.length ? `String(${exprs.join(", ")})` : "''";
            i = j + 1;
        } else { out += c; i++; }
    }
    return out;
}

function cadeiaPerigosa(a) {
    const re = /(?:\?\.|\.)\s*(?:response|config|request)\b((?:\s*(?:\?\.|\.)\s*[\w$]+)*)/g;
    let m;
    while ((m = re.exec(a))) {
        const resto = m[1].match(/[\w$]+/g);
        if (!resto || !TERMINAL_ESCALAR.has(resto[resto.length - 1])) return true;
    }
    return false;
}

function erroEmbrulhado(a) {
    const re = /[A-Za-z_$][\w$]*/g;
    let m;
    while ((m = re.exec(a))) {
        const nome = m[0];
        const antes = a.slice(0, m.index);
        if (/(\?\.|\.)\s*$/.test(antes) || !ERRO_CRU.test(nome)) continue;
        if (/^\s*(\?\.|\.|\[|\()/.test(a.slice(m.index + nome.length))) continue; // membro ou chamada
        if (/^\s*:/.test(a.slice(m.index + nome.length)) && /[{,]\s*$/.test(antes)) continue; // chave de objeto
        // Que parêntese/chaveta está aberto à volta do identificador?
        const pilha = [];
        for (let i = 0; i < antes.length; i++) {
            if ("([{".includes(antes[i])) pilha.push({ c: antes[i], i });
            if (")]}".includes(antes[i])) pilha.pop();
        }
        for (const { c, i } of pilha) {
            if (c === "{" || c === "[") return true;
            if (c === "(" && /JSON\s*\.\s*stringify\s*$|structuredClone\s*$/.test(antes.slice(0, i))) return true;
        }
    }
    return false;
}

const argumentoCru = (a) => {
    const codigo = semTexto(a);
    return ERRO_CRU.test(a) || MEMBRO_PERIGOSO.test(a)
        || cadeiaPerigosa(codigo) || erroEmbrulhado(codigo) || /\.\s*toJSON\s*\(/.test(codigo);
};

function ofensasErroWarn(ficheiro) {
    const texto = readFileSync(ficheiro, "utf8").split("\n").map(codigoDaLinha).join("\n");
    return chamadasErroWarn(texto)
        .filter(({ args }) => args.some(argumentoCru))
        .map(({ linha, fonte }) => `${relative(ROOT, ficheiro)}:${linha}: ${fonte.replace(/\s+/g, " ")}`);
}

// Âncora positiva: o leitor de chamadas tem mesmo de estar a ver as dezenas de
// console.error/warn que existem — se o regex deixar de casar, o teste
// seguinte passava a verde sem ter lido nada.
test("a segunda regra está mesmo a ler os console.error/warn de resources/js", () => {
    const todas = vigiados.flatMap((f) => chamadasErroWarn(readFileSync(f, "utf8")));
    assert.ok(todas.length >= 60, `esperava dezenas de console.error/warn em resources/js, vi ${todas.length}`);
    assert.ok(todas.every(({ args }) => args.length >= 1), "uma chamada saiu sem argumentos — o leitor de parênteses partiu");
});

test("nenhum console.error/warn de resources/js passa um objeto de erro ou uma resposta inteira", () => {
    const encontradas = vigiados.flatMap(ofensasErroWarn);
    assert.deepEqual(
        encontradas,
        [],
        "Estes console.error/warn passam o erro inteiro ao breadcrumb do GlitchTip:\n  "
            + encontradas.join("\n  ")
            + "\n\nO erro do axios leva config.data (o corpo do pedido) e response.data."
            + "\nPassar só texto: error?.message, error?.response?.status, ou os nomes dos"
            + "\ncampos de um erro Inertia (Object.keys(errors).join(', '))."
    );
});

// Os dois lados, com a chamada inteira como o ficheiro a teria. Vermelhos
// primeiro (âncora positiva), depois o que tem de continuar a passar.
test("segunda regra: identificador de erro cru fica vermelho, texto e .message passam", () => {
    const apanha = (fonte) => chamadasErroWarn(fonte).some(({ args }) => args.some(argumentoCru));
    for (const vermelho of [
        "console.error(error);",
        "console.error('Erro ao gravar:', error);",
        "console.warn('Compressão falhou', err);",
        "console.error(\"x\", e);",
        "console.error('x', ex)",
        "console.error('Form errors:', errors);",
        "console.error('x', axiosError);",
        "console.warn('FileSaver falhou:', saveError);",
        "console.error('x', response);",
        "console.error('x', error.response);",
        "console.error('x', error?.config);",
        "console.error('x', err.request);",
        "console.error(\n  'Erro, (com vírgulas):',\n  error\n);",
        // Revisão do #389: o corpo e o erro embrulhado (passavam todos).
        "console.warn('Pedido rejeitado:', reason);",
        "console.error('x', error.response.data);",
        "console.error('x', error?.response?.data);",
        "console.error('x', err.config.data);",
        "console.error('x', err.response.data.errors);",
        "console.error('x', { error });",
        "console.error('x', { erro: err, id });",
        "console.error('x', [err]);",
        "console.error('x', JSON.stringify(error));",
        "console.error(`x ${JSON.stringify(error)}`);",
        "console.error('x', err.toJSON());",
    ]) {
        assert.equal(apanha(vermelho), true, `devia ficar vermelho: ${vermelho}`);
    }
    for (const verde of [
        "console.error('x', error.message);",
        "console.error('x', error?.message, error?.response?.status);",
        "console.warn('CSRF token expired, attempting to refresh...');",
        "console.warn(`Unknown form type: ${formType}`);",
        "console.error('Form errors:', Object.keys(errors ?? {}).join(', '));",
        "console.error('Missing ids:', Boolean(property.id), Boolean(property.agent_id));",
        "console.error('Failed:', result.error);",
        // Revisão do #389: formas legítimas que não podem acender.
        "console.error('Falhou:', response.status);",
        "console.error('Falhou:', res.statusText);",
        "console.warn('Pedido rejeitado:', reason?.message);",
        "console.error('x', err.name, err.code);",
        "console.error('x', errors.length);",
        "console.warn('x', isError);",
        "console.error(`Falhou: ${error.message}`);",
        "console.error('x', String(err));",
        "console.error('x', { status: err.response?.status, id });",
        "console.error('Erro: {error} (response.data)');",
    ]) {
        assert.equal(apanha(verde), false, `devia passar: ${verde}`);
    }
});
