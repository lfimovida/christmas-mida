// LF-100211 — pure logic behind two FINE-apply fixes in the Mapa de Simulações.
//
//   node tests/js/simFineNewTab.test.mjs
//
//  - U2: the «a coluna deste banco já tinha valores» toast measures the bank's
//    COLUMN (simColumnIsFilled), not the whole tab — a FINE landing in a new
//    column of a tab with other banks used to claim it had replaced values.
//  - B1: a tab created by a FINE carries only the ATUAL column
//    (simScenarioLike with a keepColumn filter); copying every empty bank
//    column made the report of that scenario name banks with no offer.

import { simColumnIsFilled, simScenarioLike, simScenarioIsFilled, simBankIsCurrentLoan, simAppendBankColumn } from "../../resources/js/lib/simulationMap.js";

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

const tab = {
    name: "",
    type: "mista",
    banks: ["ATUAL", "CGD", "BPI"],
    expenses: {
        valorAquisicao: ["300000,00€", "300000,00€", "300000,00€"],
        valorEmprestimo: ["200000,00€", "200000,00€", "200000,00€"],
        prestacao: ["1051,51€", "951,59€", ""],
        seguroVidaFonte: ["", "", "simulador_lf"],
        impostosEscrituraProprio: ["", "", "1"],
    },
    rates: { spread: ["", "0,65%", ""], euribor: ["", "", ""], estruturaTaxa: ["", "", ""] },
};

// --- simColumnIsFilled ------------------------------------------------------
assert(simColumnIsFilled(tab, 1) === true, "a column with a prestação is filled");
assert(simColumnIsFilled(tab, 2) === false, "process seeds and per-column metadata do not count as values");
assert(simScenarioIsFilled(tab) === true, "…while the tab as a whole IS filled (the old, wrong measure)");
assert(simColumnIsFilled(tab, -1) === false, "a column that does not exist yet is not filled");
assert(simColumnIsFilled({ ...tab, rates: { spread: ["", "", "0,9%"] } }, 2) === true, "a rate counts as a value");
assert(simColumnIsFilled(null, 0) === false, "no scenario, no values");

// --- simScenarioLike ----------------------------------------------------------
const fineTab = simScenarioLike(tab, "variavel_6m", (name) => simBankIsCurrentLoan(name));
assert(eq(fineTab.banks, ["ATUAL"]), "a FINE-created tab keeps only the ATUAL column");
assert(fineTab.type === "variavel_6m" && fineTab.name === "", "it takes the FINE's scenario type");
assert(eq(fineTab.expenses.valorEmprestimo, ["200000,00€"]), "the process seed stays on the kept column");
assert(eq(fineTab.expenses.prestacao, [""]), "offer cells start empty");
assert(eq(fineTab.rates.spread, [""]), "every row is aligned to the kept columns");

const aquisicao = { ...tab, banks: ["CGD", "BPI", "SANTANDER"] };
const noAtual = simScenarioLike(aquisicao, "fixa", (name) => simBankIsCurrentLoan(name));
assert(eq(noAtual.banks, []) && eq(noAtual.expenses.prestacao, []), "an aquisição FINE tab starts with no columns at all");

const manual = simScenarioLike(tab, null);
assert(eq(manual.banks, ["ATUAL", "CGD", "BPI"]), "the manual «add scenario» still inherits every column");
assert(eq(manual.expenses.prestacao, ["", "", ""]), "…with empty offer cells");

// --- simAppendBankColumn with process seeds (review L-17) -------------------
const seeded = simScenarioLike(tab, "variavel_6m", (name) => simBankIsCurrentLoan(name));
const col = simAppendBankColumn(seeded, "BPI", { valorAquisicao: "350000,00€", valorEmprestimo: "200000,00€" });
assert(col === 1 && eq(seeded.banks, ["ATUAL", "BPI"]), "the FINE bank column is appended after ATUAL");
assert(seeded.expenses.valorAquisicao[1] === "350000,00€", "the new column carries the process valor de aquisição");
assert(seeded.expenses.valorEmprestimo[1] === "200000,00€", "the new column carries the process valor do empréstimo");
assert(seeded.expenses.prestacao[1] === "" && seeded.rates.spread[1] === "", "offer cells of the new column start empty");
const unseeded = simScenarioLike(tab, null);
simAppendBankColumn(unseeded, "UCI");
assert(unseeded.expenses.valorEmprestimo[3] === "", "without seeds a new column is still blank");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nall assertions passed");
