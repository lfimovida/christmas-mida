// Impostos de escritura (IMT + Imposto do Selo) — UM VALOR POR COLUNA (08/09).
//
//   node tests/js/simMapImpostosEscritura.test.mjs
//
// O LF-1150 (04/09) tinha-os posto ao nível do cenário; a 08/09 o Francisco
// reverteu: cada banco aprova um montante diferente, e o Selo sobre o crédito
// muda com ele. Escrever numa célula escreve só nessa célula; a FINE preenche só
// a sua coluna; e há uma ação explícita para copiar às outras colunas.

import {
    simAppendBankColumn,
    simBuildView,
    simMatchingScenarioIndex,
    simTaxCopyToOthers,
    simTaxSetCell,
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

const scenarioWith = (banks, type = null, name = "Cenário 1") => ({
    name,
    type,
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

// --- escrever numa célula escreve só nessa célula ----------------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    simTaxSetCell(s, 1, "8.500,00€");
    assert(
        eq(s.expenses.impostosEscritura, ["", "8.500,00€", ""]),
        "escrever o IMT na coluna do BPI não toca na CGD nem no Santander"
    );
    assert(s.impostosEscrituraComum === "", "não há valor comum do cenário");
}

// --- copiar para as outras colunas é uma ação explícita ----------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    simTaxSetCell(s, 0, "8.500,00€");
    simTaxSetCell(s, 2, "9.100,00€");
    simTaxCopyToOthers(s, 0);
    assert(
        eq(s.expenses.impostosEscritura, ["8.500,00€", "8.500,00€", "8.500,00€"]),
        "copiar leva o valor da CGD a todas as outras colunas, mesmo às preenchidas"
    );
    // … e cada coluna continua independente a seguir.
    simTaxSetCell(s, 1, "9.900,00€");
    assert(
        eq(s.expenses.impostosEscritura, ["8.500,00€", "9.900,00€", "8.500,00€"]),
        "depois de copiar, editar uma coluna não arrasta as outras"
    );
}

{
    const s = scenarioWith(["CGD", "BPI"]);
    simTaxCopyToOthers(s, 0);
    assert(eq(s.expenses.impostosEscritura, ["", ""]), "copiar uma célula vazia não apaga nada");
}

// --- colunas acrescentadas depois nascem vazias ------------------------------

{
    const s = scenarioWith(["CGD", "BPI"]);
    simTaxSetCell(s, 0, "8.500,00€");
    const idx = simAppendBankColumn(s, "UCI");
    assert(s.expenses.impostosEscritura[idx] === "", "a coluna nova nasce sem impostos — são do banco, e este ainda não disse nada");
    assert(s.expenses.impostosEscritura[0] === "8.500,00€", "a CGD mantém o seu valor");
}

// --- nota do total incompleto: "sem FINE" vs "faltam campos" ------------------

{
    const s = scenarioWith(["CGD", "BPI", "SANTANDER"]);
    // CGD completa; BPI sem nada (sem FINE); Santander com FINE mas sem DPA.
    s.expenses.outrasObrigacoes = ["202,80€", "", "962,00€"];
    s.expenses.custosOperacao = ["915,00€", "", ""];
    s.expenses.impostosEscritura = ["10.822,02€", "10.822,02€", "10.822,02€"];

    const withFines = simBuildView(s, "primeiroMes", { hasFine: (bank) => bank !== "BPI" });
    assert(
        withFines.incompleteNote.includes("BPI ainda não enviou a FINE"),
        "banco sem FINE: a nota diz que ainda não enviou a FINE"
    );
    assert(
        !withFines.incompleteNote.includes("BPI — falta"),
        "banco sem FINE: a nota NÃO lista campos para a GC completar"
    );
    assert(
        withFines.incompleteNote.includes("SANTANDER — falta DPA (Documento particular autenticado)"),
        "banco com FINE incompleta: a nota lista o campo em falta"
    );
    assert(
        withFines.incompleteNote.includes(", que a tua Gestora de Crédito completa"),
        "… e diz que é a GC que os completa"
    );

    const legacy = simBuildView(s, "primeiroMes");
    assert(
        legacy.incompleteNote.includes("BPI — falta"),
        "sem informação de FINEs, a nota continua a listar os campos (comportamento anterior)"
    );

    const twoWithout = simBuildView(s, "primeiroMes", { hasFine: () => false });
    assert(
        twoWithout.incompleteNote.startsWith("Total incompleto: BPI e SANTANDER ainda não enviaram a FINE"),
        "vários bancos sem FINE juntam-se numa frase no plural"
    );
}

// --- separador ativo sobrevive à reconstrução a partir do servidor -----------

{
    const rebuilt = [scenarioWith(["CGD"], null, "Cenário 1"), scenarioWith(["CGD"], "taxa_fixa", ""), scenarioWith(["CGD"], null, "Multiopções")];
    assert(simMatchingScenarioIndex(rebuilt, rebuilt[1], 0) === 1, "cenário com tipo: encontra-se pelo tipo");
    assert(simMatchingScenarioIndex(rebuilt, rebuilt[2], 0) === 2, "cenário livre: encontra-se pelo nome");
    assert(simMatchingScenarioIndex(rebuilt, { type: "taxa_mista", name: "" }, 1) === 1, "sem correspondência: mantém a posição anterior");
    assert(simMatchingScenarioIndex(rebuilt, { type: null, name: "X" }, 7) === 2, "posição anterior fora da lista: limita ao último");
    assert(simMatchingScenarioIndex(rebuilt, null, 2) === 2, "sem cenário anterior: posição pedida");
    assert(simMatchingScenarioIndex([], rebuilt[0], 3) === 0, "lista vazia: 0");
}

if (failures > 0) {
    console.error(`\n${failures} falha(s)`);
    process.exit(1);
}
console.log("\nOK");
