// Pure-logic test for the Mapa de Simulações' starting bank columns (LF-267).
// The repo has no JS test runner, so this runs directly under node and exits
// non-zero on the first failed assertion.
//
//   node tests/js/simBlankScenarioBanks.test.mjs
//
// A product sold through a single lender must open on that lender's column and
// no other; every other product opens on the full list of mutuantes.

import { simBlankScenario, SIM_DEFAULT_BANKS } from "../../resources/js/lib/simulationMap.js";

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

// --- the default list -------------------------------------------------------

assert(
    eq(SIM_DEFAULT_BANKS, ["CGD", "BPI", "SANTANDER", "UCI", "CA", "BANKINTER", "NOVOBANCO"]),
    "the default columns are the seven mutuantes, Novo Banco included"
);

// --- an ordinary product ----------------------------------------------------

const normal = simBlankScenario(0, "100000", false, "120000");
assert(eq(normal.banks, SIM_DEFAULT_BANKS), "an ordinary product opens on every mutuante");

const transfer = simBlankScenario(0, "100000", true, "120000");
assert(
    eq(transfer.banks, ["ATUAL", ...SIM_DEFAULT_BANKS]),
    "a Transferência still leads with the client's current loan column"
);

// --- a product sold through one lender --------------------------------------

const exclusive = simBlankScenario(0, "12000", false, "12000", null, "NOVOBANCO");
assert(eq(exclusive.banks, ["NOVOBANCO"]), "an exclusive product opens on that lender alone");

// Every per-bank row has to be sized to the columns, or the map renders values
// against columns that do not exist.
assert(exclusive.expenses.valorAquisicao.length === 1, "expense rows are sized to the single column");
assert(exclusive.expenses.prestacao.length === 1, "the instalment row is sized to the single column");

// The exclusive rule must not swallow the Transferência column, which is the
// client's own current loan and not a bank we send to.
const exclusiveTransfer = simBlankScenario(0, "12000", true, "12000", null, "NOVOBANCO");
assert(
    eq(exclusiveTransfer.banks, ["ATUAL", "NOVOBANCO"]),
    "ATUAL survives alongside the exclusive lender"
);

// --- absence of the rule is the ordinary case -------------------------------

assert(
    eq(simBlankScenario(0, "1", false, "1", null, null).banks, SIM_DEFAULT_BANKS),
    "an explicit null exclusive bank behaves like no rule at all"
);

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed.`);
    process.exit(1);
}
console.log("\nAll simulation-map starting-column assertions passed.");
