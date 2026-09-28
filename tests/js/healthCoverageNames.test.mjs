// LF-100302 — o simulador público de saúde tem de mostrar NOMES COMERCIAIS, não
// as etiquetas internas da seguradora.
//
// O ecrã mostrava o campo `descricao` da resposta da API tal e qual: «Cmp Saude
// 1», «Cmp Saude 2», «Internacional», «Consultas», «Dentinet». E escrevia «Sem
// limite» sempre que a API mandava `capital: 0` — que não é «sem limite», é o
// campo não vir (Morte por Acidente são 25.000 €, o Ambulatório do Simples são
// 1.000 €). Esse é o pior dos dois: ilegível passa a errado.
//
// O que este ficheiro prova, nos dois sentidos:
//   A. CATÁLOGO — todos os códigos que a API devolve mesmo (LF-100173 §2.1:
//      0, 4, 17, 19, 22, 23, 36, 42, 43, 45, 46) resolvem para um nome
//      comercial; um código DESCONHECIDO cai no código cru («Cobertura 99»),
//      nunca em `undefined`, vazio ou num nome adivinhado.
//   B. CONTROLO POSITIVO — um código conhecido tem de dar o NOME, não o código.
//      Sem esta metade, uma implementação que devolvesse sempre «Cobertura N»
//      passava no teste A inteiro.
//   C. ECRÃ — o componente real, renderizado com uma resposta com a forma
//      verdadeira, não mostra nenhuma etiqueta interna e não afirma «Sem limite»
//      onde o capital é conhecido.
//
//   node tests/js/healthCoverageNames.test.mjs

import {
    HEALTH_COVERAGE_CATALOG,
    healthCoverageLines,
} from "../../resources/js/lib/healthCoverageCatalog.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";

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
// Fixture: a forma real da resposta do Real Vida (LF-100173 §2.1). Os códigos e
// os capitais são os que a API devolveu nas 8 respostas reais analisadas; o
// código 99 NÃO existe — está aqui de propósito, para ver o que o ecrã faz com
// uma cobertura que a Real Vida acrescente amanhã e nós ainda não saibamos
// nomear.
// ---------------------------------------------------------------------------
const cob = (codigo, descricao, capital, premioTotal) => ({ codigo, descricao, capital, premioTotal });

const planos = [
    {
        tipo: 40,
        premioTotal: 151.11,
        coberturasObrigatorias: [
            cob(0, "COBERTURA PRINCIPAL", 0, 145.05),
            cob(19, "CMP SAUDE 3", 0, 6.06),
        ],
        coberturasOpcionais: [
            cob(4, "MORTE POR ACIDENTE", 0, 29.11),
            cob(23, "INTERNACIONAL", 0, 24.25),
            cob(42, "AMBULATORIO", 0, 291.21),
            cob(46, "CONSULTAS", 0, 157.66),
            cob(43, "ESTOMATOLOGIA", 250, 145.53),
            cob(43, "ESTOMATOLOGIA", 500, 218.29),
            cob(45, "DENTINET", 0, 58.21),
            cob(99, "CMP SAUDE 4", 0, 10.0), // inventado: o código que não conhecemos
        ],
    },
    {
        tipo: 41,
        premioTotal: 403.9,
        coberturasObrigatorias: [
            cob(0, "COBERTURA PRINCIPAL", 0, 332.35),
            cob(19, "CMP SAUDE 3", 0, 6.06),
            cob(22, "PARTO", 0, 65.49),
        ],
        coberturasOpcionais: [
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
        ],
    },
    {
        tipo: 42,
        premioTotal: 1205.34,
        coberturasObrigatorias: [
            cob(0, "COBERTURA PRINCIPAL", 0, 332.35),
            cob(19, "CMP SAUDE 3", 0, 6.06),
            cob(22, "PARTO", 0, 65.49),
        ],
        coberturasOpcionais: [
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
        ],
    },
];
const data = { numberOfPeople: 1, opcoesPlano: planos };

// ===========================================================================
// A. Todos os códigos reais resolvem para alguma coisa dizível
// ===========================================================================
console.log("\n-- A. cobertura do catálogo --");

const CODIGOS_REAIS = [0, 4, 17, 19, 22, 23, 36, 42, 43, 45, 46];
for (const codigo of CODIGOS_REAIS) {
    assert(codigo in HEALTH_COVERAGE_CATALOG, `o código ${codigo} está no catálogo`);
}

for (const plano of planos) {
    for (const cov of [...plano.coberturasObrigatorias, ...plano.coberturasOpcionais]) {
        if (cov.codigo === 99) continue;
        const { linhas, desconhecida } = healthCoverageLines(plano.tipo, cov);
        assert(!desconhecida, `plano ${plano.tipo}, código ${cov.codigo}: reconhecido`);
        assert(linhas.length > 0, `plano ${plano.tipo}, código ${cov.codigo}: dá pelo menos uma linha`);
        assert(
            linhas.every((l) => typeof l.nome === "string" && l.nome.trim() !== ""),
            `plano ${plano.tipo}, código ${cov.codigo}: nenhuma linha sai vazia ou undefined`,
        );
        assert(
            linhas.every((l) => typeof l.detalhe === "string"),
            `plano ${plano.tipo}, código ${cov.codigo}: o detalhe é sempre texto (vazio quando não se sabe)`,
        );
        assert(
            linhas.every((l) => !/cmp\s*saude/i.test(l.nome)),
            `plano ${plano.tipo}, código ${cov.codigo}: o nome não é a etiqueta interna`,
        );
    }
}

// ===========================================================================
// B. Controlo positivo e código desconhecido — as duas direções
// ===========================================================================
console.log("\n-- B. controlo positivo / código desconhecido --");

// B1. Conhecido dá o NOME COMERCIAL. Sem isto, devolver sempre o código cru
// passaria em A.
const esperados = [
    [41, 17, "Reforço de capital de Hospitalização por Doenças Graves"],
    [41, 36, "Reforço de capital de Ambulatório por Doenças Graves"],
    [40, 46, "Ambulatório Consultas"],
    [40, 45, "Acesso à Rede Dentinet"],
    [40, 42, "Ambulatório Capital"],
    [41, 22, "Parto"],
];
for (const [tipo, codigo, nome] of esperados) {
    const { linhas } = healthCoverageLines(tipo, { codigo, descricao: "X", capital: 0 });
    assert(linhas[0].nome === nome, `plano ${tipo}, código ${codigo} → «${nome}» (vi «${linhas[0].nome}»)`);
    assert(linhas[0].nome !== `Cobertura ${codigo}`, `plano ${tipo}, código ${codigo} NÃO cai no código cru`);
}

// B2. As coberturas que a API manda como UMA e o site mostra como VÁRIAS.
const internacional = healthCoverageLines(40, { codigo: 23, descricao: "INTERNACIONAL", capital: 0 }).linhas;
assert(internacional.length === 4, `o código 23 dá as 4 linhas comerciais (vi ${internacional.length})`);
assert(
    internacional.map((l) => l.nome).join(" | ") ===
        "Segunda Opinião Médica Internacional | Acesso à Rede Ibérica | Acesso à Rede Bem-Estar | Programa de Acompanhamento de Doentes",
    "o código 23 dá as quatro linhas pela ordem do site da RVS",
);
const morte = healthCoverageLines(40, { codigo: 4, descricao: "MORTE POR ACIDENTE", capital: 0 }).linhas;
assert(morte.length === 2, "o código 4 dá as 2 linhas (subscrição cumulativa)");

// B3. Desconhecido → código cru, com `desconhecida: true` e a descrição da API
// por baixo. Nunca `undefined`, nunca vazio, nunca um nome plausível.
const novo = healthCoverageLines(41, { codigo: 99, descricao: "CMP SAUDE 4", capital: 0 });
assert(novo.desconhecida === true, "um código fora do catálogo é assinalado como desconhecido");
assert(novo.linhas.length === 1, "um código desconhecido dá uma linha");
assert(novo.linhas[0].nome === "Cobertura 99", `o nome é o código cru (vi «${novo.linhas[0].nome}»)`);
assert(novo.linhas[0].detalhe === "Cmp Saude 4", "a descrição da API fica visível por baixo, para se poder perguntar");
assert(!/undefined|NaN/.test(JSON.stringify(novo)), "nada de `undefined` a chegar ao ecrã");

// ===========================================================================
// C. Capitais: «Sem limite» só onde é verdade
// ===========================================================================
console.log("\n-- C. capitais --");

// Os dois casos que o cartão nomeia: a API manda `capital: 0` e o valor real é
// conhecido pela página estática que se vai retirar.
const morteSimples = healthCoverageLines(40, { codigo: 4, capital: 0 }).linhas;
assert(morteSimples[0].detalhe === "25.000 €", `Morte por Acidente: 25.000 € (vi «${morteSimples[0].detalhe}»)`);
assert(morteSimples[0].detalhe !== "Sem limite", "Morte por Acidente NÃO é «Sem limite»");
const ambSimples = healthCoverageLines(40, { codigo: 42, capital: 0 }).linhas;
assert(ambSimples[0].detalhe === "1.000 €", `Ambulatório no Simples: 1.000 € (vi «${ambSimples[0].detalhe}»)`);
assert(ambSimples[0].detalhe !== "Sem limite", "Ambulatório no Simples NÃO é «Sem limite»");

// O capital que a API MANDA ganha ao da tabela — é o desta cotação.
assert(
    healthCoverageLines(41, { codigo: 42, capital: 2000 }).linhas[0].detalhe === "2.000 €",
    "o capital que a API manda é o que se mostra (Ambulatório 2.000 €)",
);
assert(
    healthCoverageLines(40, { codigo: 43, capital: 250 }).linhas[0].detalhe === "250 €",
    "Estomatologia 250 € vem da API",
);

// O capital muda com o plano: a Hospitalização são 20.000 / 50.000 / 100.000 €.
const hosp = (tipo) => healthCoverageLines(tipo, { codigo: 0, capital: 0 }).linhas[0].detalhe;
assert(hosp(40) === "20.000 €" && hosp(41) === "50.000 €" && hosp(42) === "100.000 €",
    `Hospitalização por plano: ${hosp(40)} / ${hosp(41)} / ${hosp(42)}`);
assert(hosp(40) !== hosp(41), "o capital NÃO é o mesmo nos três planos (uma tabela sem plano estaria errada)");

// Onde as fontes não dizem, não se diz nada — nunca «Sem limite».
const reforcoSimples = healthCoverageLines(40, { codigo: 17, capital: 0 }).linhas[0];
assert(reforcoSimples.nome === "Reforço de capital de Hospitalização por Doenças Graves",
    "um código conhecido num plano sem capital documentado mantém o NOME");
assert(reforcoSimples.detalhe === "", `…e fica sem detalhe, não com «Sem limite» (vi «${reforcoSimples.detalhe}»)`);

// «Sem limite» continua a existir onde é a verdade documentada.
assert(healthCoverageLines(40, { codigo: 45, capital: 0 }).linhas[0].detalhe === "Sem limite",
    "Dentinet é mesmo «Sem limite» (a página estática afirma-o)");

// ===========================================================================
// D. O ecrã real
// ===========================================================================
console.log("\n-- D. componente renderizado --");

const SimulatorHealthResult = await loadComponent("Components/Simulator/SimulatorHealthResult.jsx");
const html = renderPage(SimulatorHealthResult, { data, isPublic: false });
const texto = plain(html);

// D1. Nenhuma etiqueta interna chega ao cliente.
// «Cmp Saude 4» é a exceção deliberada: é o código 99, que não está no
// catálogo — aí a etiqueta da API é o que temos, e mostrá-la é melhor do que
// inventar um nome (ver D3).
for (const interna of ["Cmp Saude 1", "Cmp Saude 2", "Cmp Saude 3", "CMP SAUDE", "Cobertura Principal", "COBERTURA PRINCIPAL", "Ambulatorio", "AMBULATORIO"]) {
    assert(!texto.includes(interna), `o ecrã não mostra «${interna}»`);
}

// D2. Mostra os nomes comerciais — incluindo os dois que o cartão nomeia.
for (const nome of [
    "Reforço de capital de Hospitalização por Doenças Graves", // era «Cmp Saude 1»
    "Reforço de capital de Ambulatório por Doenças Graves",    // era «Cmp Saude 2»
    "Segunda Opinião Médica Internacional",                    // era «Internacional»
    "Programa de Acompanhamento de Doentes",
    "Ambulatório Consultas",                                   // era «Consultas»
    "Acesso à Rede Dentinet",                                  // era «Dentinet»
    "Hospitalização",
    "Médico ao Domicílio",
]) {
    assert(texto.includes(nome), `o ecrã mostra «${nome}»`);
}

// D3. O código desconhecido aparece como código cru, não como um nome inventado
// nem como uma linha em falta: o cliente continua a poder selecioná-lo (mexe no
// preço), por isso escondê-lo era esconder-lhe uma escolha.
assert(texto.includes("Cobertura 99"), "o código sem correspondência aparece como «Cobertura 99»");
assert(texto.includes("Cmp Saude 4"), "…com a etiqueta da API por baixo, para se poder perguntar à Real Vida");
const caixas = (html.match(/<input\b[^>]*type="checkbox"/g) || []).length;
// Uma caixa por cobertura OFERECIDA — que já não é o mesmo que «por cobertura
// que a API devolve». No Total, os códigos 4, 17, 23, 36, 42 e 46 vêm no prémio
// do plano e deixaram de estar à venda (LF-100173 §8 pergunta 4); sobram lá as
// três de Estomatologia/Dentinet. Nos planos 40 e 41 não mudou nada.
const INCLUIDAS_NO_TOTAL = [4, 17, 23, 36, 42, 46];
const oferecidas = planos.reduce(
    (n, p) => n + p.coberturasOpcionais.filter((c) => !(p.tipo === 42 && INCLUIDAS_NO_TOTAL.includes(c.codigo))).length,
    0,
);
assert(oferecidas === 21, `8 + 10 + 3 = 21 coberturas oferecidas no fixture (contei ${oferecidas})`);
assert(
    planos.find((p) => p.tipo === 42).coberturasOpcionais.length === 10,
    "e o fixture continua a mandar ao ecrã as DEZ que a API devolve no Total — é o componente que tira as oito",
);
// Desde o LF-100303 uma cobertura de VÁRIAS linhas comerciais tem uma caixa
// por linha (todas a mesma opção — ver `healthCoverageLinesGrouped.test.mjs`).
// Por isso o que se conta aqui são LINHAS oferecidas, não coberturas: no
// fixture, o código 4 são 2 linhas e o 23 são 4, nos planos 40 e 41 (no Total
// não estão à venda).
const linhasOferecidas = planos.reduce(
    (n, p) =>
        n +
        p.coberturasOpcionais
            .filter((c) => !(p.tipo === 42 && INCLUIDAS_NO_TOTAL.includes(c.codigo)))
            .reduce((m, c) => m + healthCoverageLines(p.tipo, c).linhas.length, 0),
    0,
);
assert(linhasOferecidas === 29, `21 coberturas = 29 linhas comerciais oferecidas (contei ${linhasOferecidas})`);
assert(caixas === linhasOferecidas,
    `continua a haver uma caixa por linha oferecida, incluindo a desconhecida (${linhasOferecidas}; vi ${caixas})`);

// D4. Uma cobertura da API = UMA opção, mesmo quando são 4 linhas comerciais:
// as quatro linhas do código 23 vivem no MESMO <fieldset>, cada uma com a sua
// caixa, e as quatro caixas têm o `id` da MESMA chave de opção (`41-23-0`).
const labels = html.match(/<label\b[^>]*>[\s\S]*?<\/label>/g) || [];
assert(labels.length === linhasOferecidas, `${linhasOferecidas} linhas selecionáveis (vi ${labels.length})`);
const fieldsets = html.match(/<fieldset\b[^>]*>[\s\S]*?<\/fieldset>/g) || [];
const grupoInternacional = fieldsets.map(plain).find((t) => t.includes("Segunda Opinião Médica Internacional"));
assert(
    grupoInternacional &&
        ["Acesso à Rede Ibérica", "Acesso à Rede Bem-Estar", "Programa de Acompanhamento de Doentes"].every((n) =>
            grupoInternacional.includes(n),
        ),
    "as quatro linhas do código 23 vivem dentro do MESMO grupo (fieldset)",
);
const fieldsetInternacional = fieldsets.find((f) => f.includes("Segunda Opinião Médica Internacional"));
const chavesInternacional = [...fieldsetInternacional.matchAll(/ id="cobertura-([^"]+)"/g)].map((m) => m[1].replace(/-linha-\d+$/, ""));
assert(chavesInternacional.length === 4, `o código 23 tem 4 caixas (vi ${chavesInternacional.length})`);
assert(new Set(chavesInternacional).size === 1, `…todas da MESMA opção (${[...new Set(chavesInternacional)].join(", ")})`);

// D5. Os capitais errados desapareceram do ecrã.
const grupoMorte = fieldsets.map(plain).find((t) => t.includes("Morte por Acidente"));
assert(grupoMorte.includes("25.000 €"), `Morte por Acidente mostra 25.000 € (grupo: «${grupoMorte}»)`);
assert(!grupoMorte.includes("Sem limite"), "Morte por Acidente já não diz «Sem limite»");
assert(grupoMorte.includes("Ambulatório em Caso de Acidente") && grupoMorte.includes("2.500 €"),
    "…e traz a segunda linha comercial, de subscrição cumulativa");

const ambulatorios = labels.map(plain).filter((t) => t.startsWith("Ambulatório Capital"));
assert(ambulatorios.some((t) => t.includes("1.000 €")), "o Ambulatório do Simples mostra 1.000 €");
assert(!ambulatorios.some((t) => t.includes("Sem limite")), "nenhum Ambulatório diz «Sem limite»");

// ===========================================================================
// D6. A bandeira `porConfirmar` é DADO, não aviso ao cliente
// ===========================================================================
// O código 19 é a única entrada deduzida (ver o catálogo). A bandeira existe
// para quem reabrir o ficheiro depois de a Real Vida responder à pergunta 5 do
// LF-100173 §8 — não para quem está a comprar: estas cinco linhas estiveram
// publicadas, com estes nomes, na `/publico/simular/saude-rvs` que este ecrã
// substituiu (retirada pelo LF-100175), por isso um «(a confirmar)» ao lado
// delas assustava sobre uma coisa que esteve no site meses.
//
// Este bloco existe para o silêncio ser DELIBERADO e não acidental: a bandeira
// continua posta (e vermelho se alguém a apagar sem resposta da seguradora) e o
// ecrã público continua sem hedge (e vermelho se alguém começar a mostrá-lo).
assert(HEALTH_COVERAGE_CATALOG[19].porConfirmar === true,
    "o código 19 continua marcado como deduzido (apagar isto exige a resposta da Real Vida)");
assert(healthCoverageLines(40, { codigo: 19, capital: 0 }).porConfirmar === true,
    "…e `healthCoverageLines` devolve essa marca, para uma superfície interna a poder ler");
assert(
    Object.entries(HEALTH_COVERAGE_CATALOG).filter(([, e]) => e.porConfirmar).length === 1,
    "é a ÚNICA entrada deduzida — uma segunda a aparecer sem nota é para discutir, não para passar",
);
for (const hedge of ["a confirmar", "por confirmar", "não confirmado"]) {
    assert(!texto.toLowerCase().includes(hedge), `o ecrã público não põe «${hedge}» ao lado de uma cobertura`);
}

// ===========================================================================
// E. A outra forma que a resposta do Total toma
// ===========================================================================
// ATENÇÃO ao que esta forma é e ao que NÃO é. A validação em browser de 23/09
// viu os códigos 4, 17, 36 e 42 entre as OBRIGATÓRIAS do Total no ramo do
// AGREGADO (`opcoesPlanoAgregado[0].opcoesPlano[tipo=42]`). No `opcoesPlano` de
// topo — o único que este componente lê — o Total vinha com obrigatórias
// `{0, 19, 22}` e as dez opcionais todas. Este bloco monta a forma do agregado
// no sítio de topo DE PROPÓSITO: não é uma resposta que se tenha observado aí,
// é a pergunta «se a API mudar o código de lista, o ecrã aguenta?».
//
// A pergunta 4 do LF-100173 §8 fechou a 23/09: as duas formas passaram a dar o
// MESMO ecrã, porque o componente deixou de oferecer no Total o que o Total já
// inclui (`healthIncludedCoverages`; prova em `healthTotalIncluidas.test.mjs`).
// A resposta vinda do topo com as dez opcionais e esta, com quatro delas entre
// as obrigatórias, produzem as mesmas três caixas e a mesma lista de incluídas.
//
// O que se decide aqui continua a ser o mesmo: o catálogo não depende da forma
// da resposta — dá o nome e o capital de um código NUM PLANO, venha ele na
// lista que vier. Este bloco corre a mesma tabela contra a forma nova, para que
// um dia em que a API mude de lista o ecrã não volte aos códigos crus em
// silêncio.
console.log("\n-- E. Total com as coberturas na lista de obrigatórias --");

const totalObrigatorias = {
    tipo: 42,
    premioTotal: 1205.34,
    coberturasObrigatorias: [
        cob(0, "COBERTURA PRINCIPAL", 0, 332.35),
        cob(19, "CMP SAUDE 3", 0, 6.06),
        cob(22, "PARTO", 0, 65.49),
        cob(4, "MORTE POR ACIDENTE", 0, 29.11),
        cob(17, "CMP SAUDE 1", 0, 14.55),
        cob(36, "CMP SAUDE 2", 0, 46.57),
        cob(42, "AMBULATORIO", 0, 291.21),
    ],
    coberturasOpcionais: [
        cob(43, "ESTOMATOLOGIA", 250, 145.53),
        cob(43, "ESTOMATOLOGIA", 500, 218.29),
        cob(45, "DENTINET", 0, 58.21),
    ],
};

const htmlTotal = renderPage(SimulatorHealthResult, {
    data: { numberOfPeople: 1, opcoesPlano: [totalObrigatorias] },
    isPublic: false,
});
const textoTotal = plain(htmlTotal);

for (const interna of ["Cmp Saude", "CMP SAUDE", "Ambulatorio", "AMBULATORIO"]) {
    assert(!textoTotal.includes(interna), `Total: nenhuma etiqueta interna («${interna}») na lista de incluídas`);
}
// Os capitais do Total são os SEUS, não os do Completo — é o que distingue uma
// tabela por plano de uma tabela por código.
for (const [nome, capital] of [
    ["Hospitalização", "100.000 €"],
    ["Reforço de capital de Hospitalização por Doenças Graves", "50.000 €"],
    ["Reforço de capital de Ambulatório por Doenças Graves", "1.500 €"],
    ["Ambulatório Capital", "3.000 €"],
    ["Morte por Acidente", "25.000 €"],
]) {
    assert(textoTotal.includes(nome), `Total: mostra «${nome}»`);
    assert(textoTotal.includes(capital), `Total: «${nome}» traz o capital do Total (${capital})`);
}
assert(!textoTotal.includes("25.000 € Reforço"), "Total: o reforço de Hospitalização não herda os 25.000 € do Completo");
// E só Estomatologia/Dentinet continuam selecionáveis nesta forma.
const caixasTotal = (htmlTotal.match(/<input\b[^>]*type="checkbox"/g) || []).length;
assert(caixasTotal === 3, `Total: 3 caixas de seleção nesta forma da resposta (vi ${caixasTotal})`);
// E é o MESMO número que a outra forma dá (bloco D, plano 42): as duas leituras
// da API convergem no mesmo ecrã — que é o que tira o cliente do meio da
// contradição.
assert(
    [...html.matchAll(/ id="cobertura-(42-[^"]+)"/g)].map((m) => m[1]).sort().join(" ") ===
        [...htmlTotal.matchAll(/ id="cobertura-(42-[^"]+)"/g)].map((m) => m[1]).sort().join(" "),
    "as duas formas da resposta dão exatamente as mesmas caixas no Total",
);

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll health coverage naming assertions passed.");
