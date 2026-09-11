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
import { fineNewScenario } from "../../resources/js/lib/fineReview.js";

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

// --- fineNewScenario: a Transferência mantém a ATUAL ---------------------------
const seeds = { valorAquisicao: "350000,00€", valorEmprestimo: "200000,00€" };
const transfer = fineNewScenario(tab, "variavel_6m", { isTransfer: true, seeds });
assert(eq(transfer.banks, ["ATUAL"]), "a transfer FINE tab keeps the source's ATUAL column");
assert(eq(transfer.expenses.valorEmprestimo, ["200000,00€"]), "…with the source's ATUAL loan value");
const transferCol = simAppendBankColumn(transfer, "BPI", seeds);
assert(transferCol === 1 && eq(transfer.banks, ["ATUAL", "BPI"]), "the FINE bank column comes after ATUAL");
assert(transfer.expenses.valorAquisicao[1] === "350000,00€" && transfer.expenses.valorEmprestimo[1] === "200000,00€",
    "the FINE bank column carries the process valor de aquisição / empréstimo");

const noAtualSource = { ...tab, banks: ["CGD", "BPI", "UCI"] };
const rebuilt = fineNewScenario(noAtualSource, "mista", { isTransfer: true, seeds });
assert(eq(rebuilt.banks, ["ATUAL"]), "a transfer source tab without ATUAL still yields a tab with ATUAL");
assert(rebuilt.expenses.valorAquisicao[0] === "350000,00€" && rebuilt.expenses.valorEmprestimo[0] === "200000,00€",
    "the rebuilt ATUAL column carries the process seeds");
assert(Object.values(rebuilt.expenses).every(v => v.length === 1) && Object.values(rebuilt.rates).every(v => v.length === 1),
    "every row of the rebuilt tab is aligned to its one column");
simAppendBankColumn(rebuilt, "BPI", seeds);
assert(eq(rebuilt.banks, ["ATUAL", "BPI"]) && rebuilt.expenses.prestacao.length === 2, "…and the FINE bank column appends aligned");

const renamed = fineNewScenario({ ...tab, banks: ["BCP ATUAL", "CGD", "BPI"] }, "fixa", { isTransfer: true, seeds });
assert(eq(renamed.banks, ["BCP ATUAL"]), "a renamed current-loan column («BCP ATUAL») counts — no second ATUAL");

// --- revisão C-4: a coluna ATUAL vem inteira ------------------------------------
const loanTab = (banks, atualCol, atual) => {
    const n = banks.length;
    const col = (value) => Array.from({ length: n }, (_, i) => (i === atualCol ? value : ""));
    return {
        name: "",
        type: "mista",
        banks,
        expenses: {
            valorAquisicao: Array(n).fill("300000,00€"),
            valorEmprestimo: col(atual.emprestimo),
            prestacao: col(atual.prestacao),
            duracao: col(atual.duracao),
            seguroVidaFonte: Array(n).fill(""),
        },
        rates: { spread: col(atual.spread), euribor: col(atual.tan), estruturaTaxa: col(atual.estrutura) },
    };
};
const currentLoan = { emprestimo: "180000,00€", prestacao: "1051,51€", duracao: "25", spread: "1,10%", tan: "3,95%", estrutura: "Euribor a 12 meses + spread 1,10%" };
const withAtual = loanTab(["ATUAL", "CGD", "BPI"], 0, currentLoan);
const full = fineNewScenario(withAtual, "variavel_6m", { isTransfer: true, seeds });
assert(eq(full.banks, ["ATUAL"]), "C-4: the tab has the ATUAL column");
assert(full.expenses.prestacao[0] === "1051,51€" && full.expenses.duracao[0] === "25" && full.expenses.valorEmprestimo[0] === "180000,00€",
    "C-4: the current loan's prestação, prazo and loan come with it");
assert(full.rates.spread[0] === "1,10%" && full.rates.euribor[0] === "3,95%" && full.rates.estruturaTaxa[0] === "Euribor a 12 meses + spread 1,10%",
    "C-4: …and its spread, TAN and rate structure");
assert(withAtual.expenses.prestacao[0] === "1051,51€" && withAtual.expenses.prestacao[1] === "", "C-4: the source tab is not changed");

const otherTab = loanTab(["BCP ATUAL", "UCI"], 0, currentLoan);
const fromOther = fineNewScenario(noAtualSource, "mista", { isTransfer: true, seeds, scenarios: [noAtualSource, otherTab] });
assert(eq(fromOther.banks, ["BCP ATUAL"]), "C-4: a source without ATUAL takes the filled current-loan column of another tab");
assert(fromOther.expenses.prestacao[0] === "1051,51€" && fromOther.rates.spread[0] === "1,10%" && fromOther.expenses.valorAquisicao[0] === "300000,00€",
    "C-4: …with all of its values");
assert(Object.values(fromOther.expenses).every(v => v.length === 1) && Object.values(fromOther.rates).every(v => v.length === 1),
    "C-4: …aligned to its one column");

const seedOnlyAtual = { ...tab, banks: ["ATUAL", "CGD", "BPI"], expenses: { ...tab.expenses, prestacao: ["", "951,59€", ""] } };
const refilled = fineNewScenario(seedOnlyAtual, "fixa", { isTransfer: true, seeds, scenarios: [seedOnlyAtual, otherTab] });
assert(refilled.banks[0] === "ATUAL" && refilled.expenses.prestacao[0] === "1051,51€" && refilled.rates.estruturaTaxa[0] === "Euribor a 12 meses + spread 1,10%",
    "C-4: a source whose ATUAL holds only the seeds takes the full column from a tab that has it");

const aquisicaoTab = fineNewScenario(noAtualSource, "fixa", { isTransfer: false, seeds });
assert(eq(aquisicaoTab.banks, []), "outside a transfer no ATUAL column is invented");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nall assertions passed");
