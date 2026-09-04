// LF-1150 — IMT + Imposto do Selo são um valor do CENÁRIO, não da coluna.
//
//   node tests/js/simMapImpostosEscritura.test.mjs
//
// Estes são os helpers puros que o editor (Detail.jsx) usa nas células da linha
// "Impostos de escritura": escrever numa coluna que segue o valor comum escreve
// o valor comum e todas as outras acompanham; uma coluna pode passar a ter
// valor próprio e deixa de seguir; e as despesas de escritura (Custos
// Contratuais / DPA), essas, continuam mesmo de cada banco.

import {
    simBlankScenario,
    simScenarioFromBackend,
    simAppendBankColumn,
    simScenarioIsFilled,
    simTaxShared,
    simTaxColumnIsOwn,
    simTaxSetShared,
    simTaxSetCell,
    simTaxSetColumnIsOwn,
    simTaxSyncColumns,
} from "../../resources/js/lib/simulationMap.js";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}
const eq = (a, b) => JSON.stringify(a) === JSON.stringify(b);

const scenarioWith = (banks) => ({
    name: "Cenário 1",
    type: null,
    impostosEscrituraComum: "",
    banks: [...banks],
    expenses: {
        valorAquisicao: banks.map(() => "100000"),
        valorEmprestimo: banks.map(() => "90000"),
        prestacao: banks.map(() => ""),
        duracao: banks.map(() => ""),
        seguroVida: banks.map(() => ""),
        seguroVidaFonte: banks.map(() => ""),
        multirriscos: banks.map(() => ""),
        outrasObrigacoes: banks.map(() => ""),
        custosOperacao: banks.map(() => ""),
        impostosEscritura: banks.map(() => ""),
        impostosEscrituraProprio: banks.map(() => ""),
    },
    rates: { spread: banks.map(() => ""), euribor: banks.map(() => ""), estruturaTaxa: banks.map(() => "") },
});

// --- AC1: escrever numa coluna preenche as restantes -------------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    simTaxSetCell(s, 1, "8.500,00€"); // a GC escreve na coluna do BPI
    assert(
        eq(s.expenses.impostosEscritura, ["8.500,00€", "8.500,00€", "8.500,00€"]),
        "escrever o IMT numa coluna preenche todas as colunas do cenário"
    );
    assert(simTaxShared(s) === "8.500,00€", "o valor escrito passa a ser o valor comum do cenário");
}

// --- as despesas de escritura NÃO propagam -----------------------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    s.expenses.custosOperacao[0] = "915,00€";
    s.expenses.outrasObrigacoes[0] = "202,80€";
    simTaxSetCell(s, 0, "8.500,00€");
    assert(
        eq(s.expenses.custosOperacao, ["915,00€", "", ""]),
        "o DPA continua a ser de cada banco — propagá-lo escondia a diferença entre colunas"
    );
    assert(
        eq(s.expenses.outrasObrigacoes, ["202,80€", "", ""]),
        "os Custos Contratuais continuam a ser de cada banco"
    );
}

// --- AC2: valor próprio por coluna -------------------------------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    simTaxSetShared(s, "8.500,00€");
    simTaxSetColumnIsOwn(s, 1, true);
    simTaxSetCell(s, 1, "9.100,00€");
    assert(simTaxColumnIsOwn(s, 1), "a coluna marcada fica com valor próprio (vê-se que diverge)");
    assert(
        eq(s.expenses.impostosEscritura, ["8.500,00€", "9.100,00€", "8.500,00€"]),
        "a coluna com valor próprio não é tocada pelo valor comum"
    );

    // O comum muda outra vez: só as colunas que o seguem acompanham.
    simTaxSetCell(s, 0, "8.750,00€");
    assert(
        eq(s.expenses.impostosEscritura, ["8.750,00€", "9.100,00€", "8.750,00€"]),
        "mudar o comum não mexe na coluna que diverge"
    );

    // ... e há caminho de volta.
    simTaxSetColumnIsOwn(s, 1, false);
    assert(
        eq(s.expenses.impostosEscritura, ["8.750,00€", "8.750,00€", "8.750,00€"]),
        "voltar a seguir o comum reassume o valor do cenário"
    );
}

// --- colunas acrescentadas depois --------------------------------------------

{
    const s = scenarioWith(["CGD", "BPI"]);
    simTaxSetShared(s, "8.500,00€");
    const idx = simAppendBankColumn(s, "UCI");
    assert(
        s.expenses.impostosEscritura[idx] === "8.500,00€",
        "uma coluna acrescentada DEPOIS nasce com os impostos do cenário"
    );
    assert(s.expenses.impostosEscrituraProprio[idx] === "", "e nasce a seguir o comum, não a divergir");
}

// --- nenhuma reescrita de um mapa antigo -------------------------------------

{
    // Um mapa gravado antes do LF-1150: valores por coluna, sem valor comum.
    const legado = simScenarioFromBackend({
        name: "Cenário 1",
        banks: [
            { bank_name: "CGD", impostos_escritura: "8.500,00€" },
            { bank_name: "BPI", impostos_escritura: "" },
        ],
    }, "90000", "100000");
    assert(simTaxShared(legado) === "", "um mapa antigo não tem valor comum nenhum");
    simTaxSyncColumns(legado);
    assert(
        eq(legado.expenses.impostosEscritura, ["8.500,00€", ""]),
        "sem valor comum nada é reescrito — a propagação vale da próxima edição em diante"
    );

    // A partir da próxima edição, sim.
    simTaxSetCell(legado, 1, "8.500,00€");
    assert(
        eq(legado.expenses.impostosEscritura, ["8.500,00€", "8.500,00€"]),
        "a primeira edição depois do LF-1150 alinha as colunas"
    );
}

// --- a marca de "valor próprio" não é um valor -------------------------------

{
    const s = simBlankScenario(0, "90000", false, "100000", null, null);
    assert(!simScenarioIsFilled(s), "um cenário novo não está preenchido");
    simTaxSetColumnIsOwn(s, 0, true);
    assert(
        !simScenarioIsFilled(s),
        "marcar uma coluna como divergente não é escrever um valor (não conta para simScenarioIsFilled)"
    );
    simTaxSetCell(s, 0, "8.500,00€");
    assert(simScenarioIsFilled(s), "escrever os impostos, esse sim, preenche o cenário");
}

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed.`);
    process.exit(1);
}
console.log("\nAll LF-1150 impostos-de-escritura assertions passed.");
