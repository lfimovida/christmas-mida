// LF-100173 — guarda de código-fonte: os fluxos PÚBLICOS não deixam
// `console.log` nenhum no código enviado ao browser de quem visita o site.
//
//   npm run test:js
//
// PORQUE EXISTE. Um `console.log` parece uma coisa local — a consola é a
// máquina de quem visita, ninguém a lê. Não é bem assim aqui: o
// `resources/js/app.jsx` faz `Sentry.init({...})` SEM `defaultIntegrations:
// false`, e a lista de integrações por omissão do `@sentry/react` 7.x inclui o
// `breadcrumbsIntegration()`, que tem `console: true` por omissão
// (node_modules/@sentry/browser/cjs/integrations/breadcrumbs.js). Cada chamada
// à consola passa portanto a *breadcrumb* e viaja, agarrada ao evento seguinte,
// até ao GlitchTip. O que estava escrito como depuração passa a ser dado
// guardado noutro sistema, com outra população de acessos e outra retenção.
//
// O QUE ISTO APANHA, EXATAMENTE. A regressão que interessa não é a chamada em
// si: é a chamada que leva um OBJETO — o estado de um formulário público, a
// resposta de uma API — porque é aí que vão NIF, email e telefone de alguém que
// não é cliente nem funcionário. Em setembro de 2026 os simuladores tinham um
// `console.log(formData)` literal no submit (removido em 6234c762c, LF-100177).
// Como não há maneira fiável de distinguir na fonte «este log leva um objeto
// com dados pessoais» de «este log leva uma string», a guarda proíbe a
// categoria inteira nestes ficheiros. É o corte que se consegue manter honesto.
//
// O QUE FICA DE FORA, DE PROPÓSITO. `console.error` e `console.warn`
// continuam permitidos: são relato genuíno de falha e, nestes ficheiros, os
// valores que recebem foram verificados um a um (erros de rede do `fetch`, que
// não transportam o corpo do pedido, e strings de `result.error`). Trocá-los
// por silêncio custava diagnóstico sem tirar dado pessoal nenhum.
//
// LIMITE CONHECIDO. A superfície é a pasta dos simuladores (recursiva, por isso
// um simulador novo entra sozinho) MAIS uma lista explícita de páginas
// públicas. Uma página pública NOVA não fica coberta até alguém a acrescentar a
// `PAGINAS_PUBLICAS`. A alternativa — varrer `resources/js` inteiro — ficava
// vermelha já hoje por causa de ~21 `console.log` do backoffice e seria
// desligada na primeira semana. Prefere-se uma guarda estreita que se mantém a
// uma larga que se ignora.

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { join, dirname, relative } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const JS_ROOT = join(ROOT, "resources", "js");
const SIMULADORES = join(JS_ROOT, "Components", "Simulator");

// Páginas públicas fora da pasta dos simuladores. Caminhos relativos a
// resources/js. Quem publicar uma página nova com formulário acrescenta-a aqui.
const PAGINAS_PUBLICAS = [
    "Pages/Recrutamento.jsx",     // formulário de candidatura: nome, email, contacto
    "Pages/PropertyDetails.jsx",  // página de imóvel: regista lead no contacto WhatsApp
];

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
 */
const eComentario = (linha) => /^\s*(\/\/|\/\*|\*)/.test(linha);

function ofensas(ficheiro) {
    return readFileSync(ficheiro, "utf8")
        .split("\n")
        .map((linha, i) => ({ linha, n: i + 1 }))
        .filter(({ linha }) => !eComentario(linha) && PROIBIDAS.test(linha))
        .map(({ linha, n }) => `${relative(ROOT, ficheiro)}:${n}: ${linha.trim()}`);
}

const simuladores = ficheirosJs(SIMULADORES);
const paginas = PAGINAS_PUBLICAS.map((p) => join(JS_ROOT, p));
const vigiados = [...simuladores, ...paginas];

// A guarda tem de falhar quando deixa de ver a superfície que diz vigiar. Sem
// isto, um `mv` da pasta dos simuladores deixava a lista vazia e o teste
// passava a verde a afirmar coisa nenhuma — o defeito do [[LF-100279]] visto do
// lado do assunto em vez do lado do corredor.
test("a guarda está mesmo a ler os ficheiros dos fluxos públicos", () => {
    assert.ok(
        simuladores.length >= 5,
        `esperava pelo menos os 5 simuladores em resources/js/Components/Simulator, vi ${simuladores.length}`
    );
    for (const nome of ["SimulatorHealth", "SimulatorHealthRVS", "SimulatorVH", "SimulatorVP", "SimulatorPersonalAccidents"]) {
        assert.ok(
            simuladores.some((f) => f.endsWith(`${nome}.jsx`)),
            `${nome}.jsx desapareceu da superfície vigiada — se mudou de sítio, corrigir o caminho aqui`
        );
    }
    for (const p of paginas) {
        // `readFileSync` rebenta se o caminho morreu: é o que se quer, em vez de
        // uma página pública sair da guarda sem ninguém dar por isso.
        assert.ok(readFileSync(p, "utf8").length > 0, `${p} está vazio`);
    }
});

test("nenhum fluxo público chama console.log/debug/info", () => {
    const encontradas = vigiados.flatMap(ofensas);
    assert.deepEqual(
        encontradas,
        [],
        "Estas chamadas viram breadcrumbs do GlitchTip e levam com elas o que lhes passarem:\n  "
            + encontradas.join("\n  ")
            + "\n\nApagar a chamada. Se for mesmo relato de falha, usar console.error e"
            + "\npassar só a mensagem — nunca o objeto do formulário nem a resposta da API."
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
