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
        "services/comissions/get-all-comissions.js",
        "services/comissions-group/create-comission-group.js",
        "Pages/Academy/Quizzes/Results.jsx",
        "Pages/Proposal/BusinessSector.jsx",
        "lib/fetchWithCsrfRetry.js",
        // LF-100333: pdfGeneratorSingle.jsx, get-all-comission-group.js e
        // SelectCreator.jsx eram âncoras mas eram código morto e saíram; as
        // âncoras passaram para o vizinho vivo de cada um (o PDF de comissão
        // que a app gera, o serviço de grupos que o ComissaoMonth ainda
        // importa, e a página onde a escolha do criador vive hoje).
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
