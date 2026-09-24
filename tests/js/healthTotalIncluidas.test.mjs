// LF-100173 §8 pergunta 4 — no plano TOTAL, o simulador vendia o que o plano já
// tem dentro.
//
// O DEFEITO: a API devolve, no Total (`tipo: 42`), as MESMAS dez coberturas
// opcionais do Completo. O ecrã desenhava-as com caixa de seleção e somava o
// prémio de cada uma que fosse marcada. Oito dessas dez já estão pagas pelo
// prémio do Total — quem as marcasse pagava-as DUAS VEZES. Está escrito no
// cartão desde 02/09/2026: «No nosso ecrã com caixas um utilizador pode
// “juntar” Ambulatório 2 000 € ao Total e pagar duas vezes.»
//
// AS QUATRO FONTES que o dizem, e a única que discorda, estão em
// `resources/js/lib/healthOptionSelection.js`, em `healthIncludedCoverages`.
// Resumo: tabela comercial, simulador da própria Real Vida,
// `opcoesPlanoAgregado` (a MESMA resposta da API) e a aritmética — 403,90 € de
// obrigatórias declaradas contra um `premioTotal` de 1.205,34 €. A voz
// discordante é o `opcoesPlano` de topo, que é o ramo que este ecrã lê.
//
// O QUE ESTE FICHEIRO PROVA — e são precisas as DUAS metades, porque uma
// implementação que escondesse tudo, ou que escondesse em todo o lado, passava
// numa metade só:
//   A. A REGRA — `splitHealthOptionals` parte a lista em vendáveis e incluídas,
//      só no Total, com uma linha por código e sem o capital da compra.
//   B. O TOTAL NÃO VENDE as oito: três caixas, e são as três certas.
//   C. CONTROLO POSITIVO — E MOSTRA-AS À MESMA, entre as incluídas, com os
//      capitais DO TOTAL. Esconder fazia o Total parecer o plano mais pobre,
//      que é o contrário da verdade.
//   D. CONTROLO POSITIVO — o COMPLETO continua a vender as dez. Uma correção
//      que valesse para os três planos partia o produto principal.
//   E. CONTROLO POSITIVO — no Total, Estomatologia e Dentinet continuam a
//      poder marcar-se E A MEXER NO PREÇO. Uma lista de caixas inertes passava
//      em A, B, C e D.
//   F. A guarda vive TAMBÉM na regra, não só no que se desenha.
//
//   node tests/js/healthTotalIncluidas.test.mjs

import {
    healthIncludedCoverages,
    healthCoverageIsIncluded,
    splitHealthOptionals,
    toggleHealthOption,
} from "../../resources/js/lib/healthOptionSelection.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";
import { render, act } from "./reactHarness.mjs";
import React from "react";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}

// ---------------------------------------------------------------------------
// A resposta real da API (LF-100173 §2.1; prémios anuais de um tomador de 31
// anos). O Total traz as MESMAS dez opcionais do Completo — é esse o defeito.
// ---------------------------------------------------------------------------
const cob = (codigo, descricao, capital, premioTotal) => ({ codigo, descricao, capital, premioTotal });

const DEZ_OPCIONAIS = [
    cob(4, "MORTE POR ACIDENTE", 0, 29.11),
    cob(23, "INTERNACIONAL", 0, 24.25),
    cob(42, "AMBULATORIO", 1000, 291.21),
    cob(42, "AMBULATORIO", 2000, 469.56),
    cob(46, "CONSULTAS", 0, 157.66),
    cob(36, "CMP SAUDE 2", 0, 46.57),
    cob(17, "CMP SAUDE 1", 0, 14.55),
    cob(43, "ESTOMATOLOGIA", 250, 145.53),
    cob(43, "ESTOMATOLOGIA", 500, 218.29),
    cob(45, "DENTINET", 0, 58.21),
];
const OBRIGATORIAS = {
    40: [cob(0, "COBERTURA PRINCIPAL", 0, 145.05), cob(19, "CMP SAUDE 3", 0, 6.06)],
    41: [cob(0, "COBERTURA PRINCIPAL", 0, 332.35), cob(19, "CMP SAUDE 3", 0, 6.06), cob(22, "PARTO", 0, 65.49)],
    42: [cob(0, "COBERTURA PRINCIPAL", 0, 332.35), cob(19, "CMP SAUDE 3", 0, 6.06), cob(22, "PARTO", 0, 65.49)],
};
const plano = (tipo) => ({
    tipo,
    premioTotal: tipo === 40 ? 151.11 : tipo === 41 ? 403.9 : 1205.34,
    coberturasObrigatorias: OBRIGATORIAS[tipo].map((c) => ({ ...c })),
    coberturasOpcionais: DEZ_OPCIONAIS.map((c) => ({ ...c })),
});

const INCLUIDAS_NO_TOTAL = [4, 17, 23, 36, 42, 46];
const VENDIDAS_NO_TOTAL = [43, 45];

// ===========================================================================
console.log("\n-- A. a regra: o que o Total já inclui --");
// ===========================================================================

assert(
    JSON.stringify(healthIncludedCoverages) === JSON.stringify({ 42: INCLUIDAS_NO_TOTAL }),
    "só o plano 42 tem coberturas incluídas, e são 4, 17, 23, 36, 42 e 46",
);
for (const codigo of INCLUIDAS_NO_TOTAL) {
    assert(healthCoverageIsIncluded(42, codigo), `o código ${codigo} já vem no prémio do Total`);
    assert(!healthCoverageIsIncluded(41, codigo), `…e NÃO vem no do Completo (${codigo})`);
    assert(!healthCoverageIsIncluded(40, codigo), `…nem no do Simples (${codigo})`);
}
for (const codigo of VENDIDAS_NO_TOTAL) {
    assert(!healthCoverageIsIncluded(42, codigo), `o código ${codigo} continua a VENDER-SE no Total`);
}

const total = splitHealthOptionals(42, plano(42).coberturasOpcionais);
assert(total.opcionais.length === 3, `Total: 3 coberturas vendáveis (vi ${total.opcionais.length})`);
assert(
    total.opcionais.map((c) => `${c.codigo}@${c.capital}`).join(" ") === "43@250 43@500 45@0",
    `Total: e são Estomatologia 250/500 e Dentinet (vi ${total.opcionais.map((c) => `${c.codigo}@${c.capital}`).join(" ")})`,
);
assert(
    total.incluidas.map((c) => c.codigo).join(",") === "4,23,42,46,36,17",
    `Total: 6 incluídas, pela ordem da API (vi ${total.incluidas.map((c) => c.codigo).join(",")})`,
);
// UMA LINHA POR CÓDIGO: a API manda o 42 duas vezes (1.000 e 2.000 €) — são
// duas ofertas da mesma cobertura, e incluída é uma só.
assert(
    total.incluidas.filter((c) => c.codigo === 42).length === 1,
    "Total: o Ambulatório aparece UMA vez nas incluídas, não uma por capital",
);
// SEM O CAPITAL DA COMPRA: 1.000/2.000 € são os capitais que o Completo vende.
// O que o Total inclui são 3.000 €, e isso está no catálogo, por plano.
assert(
    total.incluidas.every((c) => c.capital === 0),
    "Total: as incluídas saem sem capital, para o capital do PLANO ganhar ao da compra",
);
assert(
    plano(42).coberturasOpcionais.some((c) => c.capital === 2000),
    "controlo: o capital de compra existe mesmo na resposta (senão a asserção acima não provava nada)",
);

// Os outros dois planos saem intactos — a função não lhes toca.
for (const tipo of [40, 41]) {
    const r = splitHealthOptionals(tipo, plano(tipo).coberturasOpcionais);
    assert(r.incluidas.length === 0, `plano ${tipo}: nenhuma cobertura é tratada como incluída`);
    assert(r.opcionais.length === 10, `plano ${tipo}: as dez opcionais passam todas (vi ${r.opcionais.length})`);
    assert(
        JSON.stringify(r.opcionais) === JSON.stringify(plano(tipo).coberturasOpcionais),
        `plano ${tipo}: e passam sem serem tocadas`,
    );
}

// ===========================================================================
console.log("\n-- B/C/D. o ecrã --");
// ===========================================================================

const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");
const html = renderPage(SimulatorHealthResult, {
    data: { numberOfPeople: 1, opcoesPlano: [plano(40), plano(41), plano(42)] },
    isPublic: false,
});
// Uma cobertura de várias linhas comerciais tem uma caixa POR LINHA desde o
// LF-100303 (`cobertura-41-4-0-linha-1`, `-linha-2`, …), mas continua a ser
// UMA opção: aqui contam-se opções, por isso o sufixo da linha cai e a chave
// repete-se só uma vez.
const ids = [...new Set(
    [...html.matchAll(/ id="cobertura-([^"]+)"/g)].map((m) => m[1].replace(/-linha-\d+$/, "")),
)];
const doPlano = (tipo) => ids.filter((k) => k.startsWith(`${tipo}-`));

// --- B. o Total não vende as oito ------------------------------------------
console.log("\n   B. o Total deixou de as vender");
assert(doPlano(42).length === 3, `Total: 3 caixas de seleção (vi ${doPlano(42).length}: ${doPlano(42).join(" ")})`);
assert(
    doPlano(42).sort().join(" ") === "42-43-250 42-43-500 42-45-0",
    "Total: e são exatamente Estomatologia 250/500 e Dentinet",
);
for (const codigo of INCLUIDAS_NO_TOTAL) {
    assert(
        !ids.some((k) => k.startsWith(`42-${codigo}-`)),
        `Total: não há caixa nenhuma para o código ${codigo} — já está pago`,
    );
}
// E o título de grupo que ficou sem linhas desaparece com elas: um «Ambulatório»
// vazio dizia que ali havia uma escolha que já não há.
const cartoes = html.split('class="p-2"').slice(1);
assert(cartoes.length === 3, `o ecrã tem os três cartões (vi ${cartoes.length})`);
const textoTotal = plain(cartoes[2]);
assert(textoTotal.includes("TOTAL"), "o terceiro cartão é o Total");
assert(!textoTotal.includes("Opcionais Ambulatório "), "Total: não sobrou um título «Ambulatório» sem linhas por baixo");
assert(textoTotal.includes("Estomatologia / Rede Dentária"), "Total: o grupo que TEM linhas continua com título");
assert(plain(cartoes[1]).includes("Ambulatório Capital 1.000 €"), "controlo: o Completo mantém o grupo Ambulatório");

// --- C. controlo positivo: continuam à vista, como incluídas ----------------
console.log("\n   C. CONTROLO POSITIVO — e continuam à vista, como incluídas");
// Esta é a metade que uma correção «apagar as linhas» falharia. O Total INCLUI o
// que o Completo vende à parte; uma coluna mais curta dizia ao cliente que o
// plano mais caro oferece menos.
const capitaisDoTotal = [
    ["Morte por Acidente", "25.000 €"],
    ["Reforço de capital de Hospitalização por Doenças Graves", "50.000 €"],
    ["Reforço de capital de Ambulatório por Doenças Graves", "1.500 €"],
    ["Ambulatório Capital", "3.000 €"],
];
for (const [nome, capital] of capitaisDoTotal) {
    assert(textoTotal.includes(nome), `Total: continua a mostrar «${nome}»`);
    assert(textoTotal.includes(capital), `Total: «${nome}» com o capital DO TOTAL (${capital})`);
}
for (const nome of ["Segunda Opinião Médica Internacional", "Programa de Acompanhamento de Doentes", "Ambulatório Consultas"]) {
    assert(textoTotal.includes(nome), `Total: continua a mostrar «${nome}»`);
}
// Os 3.000 € do Total são os do Total: se o capital da COMPRA vencesse, o ecrã
// prometia 1.000 € a quem tem 3.000 €.
assert(!textoTotal.includes("Ambulatório Capital 1.000 €"), "Total: o Ambulatório não mostra o capital de compra do Completo");
assert(!textoTotal.includes("Ambulatório Capital 2.000 €"), "Total: nem o de 2.000 €");
assert(
    (textoTotal.match(/Ambulatório Capital/g) || []).length === 1,
    "Total: o Ambulatório aparece UMA vez, não uma por capital de compra",
);
// E estão do lado certo: fora de qualquer <label>, que é o que as torna
// clicáveis. Ver junto, mas não poder comprar.
const labelsTotal = cartoes[2].match(/<label\b[^>]*>[\s\S]*?<\/label>/g) || [];
assert(labelsTotal.length === 3, `Total: só três linhas embrulhadas em <label> (vi ${labelsTotal.length})`);
for (const [nome] of capitaisDoTotal) {
    assert(
        !labelsTotal.some((b) => plain(b).includes(nome)),
        `Total: «${nome}» não está dentro de um <label> — está listada, não à venda`,
    );
}
// O Total continua a ser o plano com MAIS linhas incluídas. É a afirmação
// comercial inteira, e é a que uma correção por eliminação inverteria.
const incluidasVisiveis = (cartao) => {
    const t = cartao.split(/Opcionais|<label/)[0];
    return (t.match(/border-b-2/g) || []).length;
};
const [nSimples, nCompleto, nTotal] = cartoes.map(incluidasVisiveis);
assert(
    nTotal > nCompleto && nCompleto >= nSimples,
    `o Total lista mais coberturas incluídas do que o Completo (${nSimples} / ${nCompleto} / ${nTotal})`,
);

// --- D. controlo positivo: o Completo não perdeu nada -----------------------
console.log("\n   D. CONTROLO POSITIVO — Simples e Completo intactos");
assert(doPlano(41).length === 10, `Completo: continua a oferecer as dez opções (vi ${doPlano(41).length})`);
assert(doPlano(40).length === 10, `Simples: continua a oferecer as dez do fixture (vi ${doPlano(40).length})`);
for (const codigo of INCLUIDAS_NO_TOTAL) {
    assert(ids.some((k) => k.startsWith(`41-${codigo}-`)), `Completo: o código ${codigo} continua à venda`);
}
assert(ids.includes("41-42-1000") && ids.includes("41-42-2000"), "Completo: os dois capitais de Ambulatório, os dois à venda");

// ===========================================================================
console.log("\n-- E. CONTROLO POSITIVO — no Total o preço ainda mexe --");
// Três caixas que não fizessem nada passavam em tudo o que está acima. Aqui
// monta-se o componente a sério e carrega-se nelas.
// ===========================================================================

const raiz = render(React.createElement(SimulatorHealthResult, {
    data: { numberOfPeople: 1, opcoesPlano: [plano(42)] },
    isPublic: false,
}));

const textos = (node, saco = []) => {
    if (node?.text !== undefined) saco.push(node.text);
    for (const f of node?.children ?? []) textos(f, saco);
    return saco;
};
const caixas = (node, saco = []) => {
    if (node?.type === "input" && node?.props?.type === "checkbox") saco.push(node);
    for (const f of node?.children ?? []) caixas(f, saco);
    return saco;
};
const preco = () => {
    const m = textos(raiz).join(" ").match(/(\d{1,3},\d{2})(?=\s*€)/);
    return m ? Number(m[1].replace(",", ".")) : null;
};
const carregar = (id) => {
    const caixa = caixas(raiz).find((c) => c.props.id === `cobertura-${id}`);
    assert(Boolean(caixa), `existe uma caixa «${id}» para carregar`);
    act(() => caixa.props.onChange());
};

const base = preco();
assert(base !== null, `o cartão do Total mostra um preço (${base} €)`);
assert(caixas(raiz).length === 3, `montado, o Total tem 3 caixas (vi ${caixas(raiz).length})`);

carregar("42-43-500");
const comEstomatologia = preco();
assert(
    Math.abs(comEstomatologia - (base + 218.29 / 12)) < 0.01,
    `Estomatologia 500 € soma o SEU prémio ao mês: ${base} → ${comEstomatologia} (esperado ${(base + 218.29 / 12).toFixed(2)})`,
);
assert(caixas(raiz).find((c) => c.props.id === "cobertura-42-43-500").props.checked === true, "…e a caixa fica marcada");

carregar("42-45-0");
const comDentinet = preco();
assert(
    Math.abs(comDentinet - (base + 58.21 / 12)) < 0.01,
    `Dentinet troca com a Estomatologia (grupo de exclusão) e fica no seu preço: ${comDentinet}`,
);
assert(
    caixas(raiz).find((c) => c.props.id === "cobertura-42-43-500").props.checked === false,
    "…e a Estomatologia desmarca-se, como a matriz da RVS manda",
);

carregar("42-45-0");
assert(Math.abs(preco() - base) < 0.01, `desmarcar devolve o preço ao do plano (${preco()} €)`);

// ===========================================================================
console.log("\n-- F. a guarda vive também na regra --");
// O ecrã já não desenha a caixa; a regra recusa a chave à mesma. A seleção nunca
// sai do browser e não há nada a jusante que a possa recusar — as duas metades
// têm de dizer o mesmo mesmo que uma delas mude.
// ===========================================================================

for (const codigo of INCLUIDAS_NO_TOTAL) {
    const chave = codigo === 42 ? "42-42-2000" : `42-${codigo}-0`;
    assert(toggleHealthOption(new Set(), chave).size === 0, `marcar «${chave}» não faz nada — já está incluída`);
}
// CONTROLO POSITIVO: a guarda é por PLANO, não por código. As mesmas chaves no
// Completo continuam a funcionar — uma guarda que apanhasse o código em todo o
// lado partia o Completo e passava na metade de cima deste bloco.
for (const codigo of INCLUIDAS_NO_TOTAL) {
    const chave = codigo === 42 ? "41-42-2000" : `41-${codigo}-0`;
    assert(toggleHealthOption(new Set(), chave).has(chave), `no Completo, «${chave}» continua a marcar-se`);
}
// E as duas que o Total vende continuam a marcar-se lá.
for (const chave of ["42-43-250", "42-43-500", "42-45-0"]) {
    assert(toggleHealthOption(new Set(), chave).has(chave), `no Total, «${chave}» continua a marcar-se`);
}
// Uma seleção que já existisse não é destruída por passar pela guarda.
const anterior = new Set(["42-45-0"]);
assert(
    toggleHealthOption(anterior, "42-42-2000").has("42-45-0"),
    "recusar uma chave incluída não limpa o que já estava marcado",
);

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll «Total já inclui» assertions passed.");
