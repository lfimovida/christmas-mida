// LF-100211 (revisão O-2) — as opções de banco da revisão de uma FINE vêm de
// TODOS os separadores do mapa, não só do separador aberto.
//
//   node tests/js/fineBankOptions.test.mjs

import { fineBankOptions } from "../../resources/js/lib/fineReview.js";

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

const cenario1 = { banks: ["ATUAL", "CGD"] };
const mista = { banks: ["BPI", "Caixa Geral de Depósitos", "BCP ATUAL", ""] };
const fixa = { banks: ["bpi", "Santander Totta", "BCP"] };

assert(eq(fineBankOptions([cenario1, mista, fixa], 0), ["ATUAL", "CGD", "BPI", "BCP ATUAL", "Santander Totta", "BCP"]),
    "a bank with a column only on another tab is an option (active tab first)");
assert(eq(fineBankOptions([cenario1, mista, fixa], 1), ["BPI", "Caixa Geral de Depósitos", "BCP ATUAL", "ATUAL", "Santander Totta", "BCP"]),
    "the active tab's columns come first, and its spelling wins");
assert(fineBankOptions([cenario1, mista], 0).filter(b => b === "Caixa Geral de Depósitos").length === 0,
    "the same bank spelled differently on another tab is not repeated");
assert(eq(fineBankOptions([{ banks: ["BCP ATUAL"] }, { banks: ["BCP"] }], 0), ["BCP ATUAL", "BCP"]),
    "a current-loan column and the same bank's offer column are both kept");
assert(eq(fineBankOptions([{ banks: ["", "  "] }], 0), []), "blank headers are never options");
assert(eq(fineBankOptions([], 0), []), "no tabs, no options");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nall assertions passed");
