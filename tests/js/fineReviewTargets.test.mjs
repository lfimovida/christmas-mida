// LF-100211 (revisão O-1) — o separador de destino de cada bloco de uma FINE.
//
//   node tests/js/fineReviewTargets.test.mjs
//
// A pré-visualização e a aplicação usam o mesmo fineGroupTargets: uma FINE com
// duas ofertas «Taxa mista» e um só separador mista mostra a 2.ª como
// «novo cenário» (e é para lá que vai), nunca comparada com o separador existente.

import { fineGroupTargets } from "../../resources/js/lib/fineReview.js";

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

const tab = (type, prestacao = "", name = "") => ({
    name,
    type,
    banks: ["CGD"],
    expenses: { valorAquisicao: ["300000,00€"], valorEmprestimo: ["200000,00€"], prestacao: [prestacao] },
    rates: { spread: [""], euribor: [""], estruturaTaxa: [""] },
});

const mista = tab("mista", "951,59€");
const twoMistas = fineGroupTargets([mista], [{ type: "mista" }, { type: "mista" }], 0);
assert(eq(twoMistas, [{ kind: "existing", idx: 0 }, { kind: "new", idx: -1 }]),
    "two mista offers, one mista tab: the first goes to the tab, the second to a NEW tab");

const twoTabs = fineGroupTargets([mista, tab("fixa", "900,00€"), tab("mista", "990,00€")], [{ type: "mista" }, { type: "mista" }], 1);
assert(eq(twoTabs, [{ kind: "existing", idx: 0 }, { kind: "existing", idx: 2 }]),
    "the n-th group of a type goes to the n-th tab of that type");

const adopt = fineGroupTargets([tab(null, "", "Cenário 1")], [{ type: "mista" }, { type: "mista" }], 0);
assert(eq(adopt, [{ kind: "adopt", idx: 0 }, { kind: "new", idx: -1 }]),
    "an empty untyped tab is adopted once; the second offer still gets a new tab");

const adoptOther = fineGroupTargets([mista, tab(null, "", "Cenário 2")], [{ type: "fixa" }], 0);
assert(eq(adoptOther, [{ kind: "adopt", idx: 1 }]), "the active tab is filled, so another empty untyped tab is adopted");

const filledUntyped = fineGroupTargets([tab(null, "800,00€", "Cenário 1")], [{ type: "fixa" }], 0);
assert(eq(filledUntyped, [{ kind: "new", idx: -1 }]), "a filled untyped tab is never adopted");

const untyped = fineGroupTargets([mista, tab("fixa")], [{ type: null }], 1);
assert(eq(untyped, [{ kind: "existing", idx: 1 }]), "a group without a type goes to the active tab");

const mixed = fineGroupTargets([tab("fixa", "900,00€"), mista], [{ type: "mista" }, { type: "fixa" }, { type: "mista" }, { type: "variavel_6m" }], 0);
assert(eq(mixed, [{ kind: "existing", idx: 1 }, { kind: "existing", idx: 0 }, { kind: "new", idx: -1 }, { kind: "new", idx: -1 }]),
    "types are matched independently of order; each unmatched group gets its own new tab");

assert(eq(fineGroupTargets([], [{ type: "mista" }], 0), [{ kind: "new", idx: -1 }]), "no tabs at all: a new tab");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nall assertions passed");
