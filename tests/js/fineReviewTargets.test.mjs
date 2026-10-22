// LF-100211 (revisão O-1) — o separador de destino de cada bloco de uma FINE.
//
//   node tests/js/fineReviewTargets.test.mjs
//
// A pré-visualização e a aplicação usam o mesmo fineGroupTargets: uma FINE com
// duas ofertas «Taxa mista» e um só separador mista mostra a 2.ª como
// «novo cenário» (e é para lá que vai), nunca comparada com o separador existente.

import { fineGroupTargets, fineClampActiveIdx } from "../../resources/js/lib/fineReview.js";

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

// LF-1405 — o cenário ativo é o destino por defeito.
{
    const activeSecondMista = fineGroupTargets([mista, tab("fixa", "900,00€"), tab("mista", "990,00€")], [{ type: "mista" }], 2);
    assert(eq(activeSecondMista, [{ kind: "existing", idx: 2 }]), "LF-1405: with the 2nd mista tab active, the mista block fills THAT tab, not the first mista");

    const emptyOther = fineGroupTargets([mista, tab("fixa")], [{ type: "variavel" }], 1);
    assert(eq(emptyOther, [{ kind: "adopt", idx: 1 }]), "LF-1405: an empty active tab of another type is adopted");

    const filledOther = fineGroupTargets([mista, tab("fixa", "900,00€")], [{ type: "variavel" }], 1);
    assert(eq(filledOther, [{ kind: "new", idx: -1 }]), "LF-1405: a filled active tab of another type is never overwritten");

    const twoOnActive = fineGroupTargets([tab("mista"), tab("mista")], [{ type: "mista" }, { type: "mista" }], 1);
    assert(eq(twoOnActive, [{ kind: "existing", idx: 1 }, { kind: "existing", idx: 0 }]), "LF-1405: the active tab takes the first block, the next block goes to the other tab of the type");

    const extra = { ...tab("mista"), key: "x1" };
    const activeExtra = fineGroupTargets([mista, extra], [{ type: "mista" }], 1);
    assert(eq(activeExtra, [{ kind: "existing", idx: 0 }]), "LF-1405: an active extra (keyed) scenario is not taken by default");

    const noActive = fineGroupTargets([mista, tab("fixa", "900,00€")], [{ type: "mista" }], 0);
    assert(eq(noActive, [{ kind: "existing", idx: 0 }]), "LF-1405: default (first tab active) behaves as before");
}

// LF-1405 r2 — MED-1: o separador ativo vazio de OUTRO tipo só é adotado se nenhum bloco da FINE for desse tipo.
{
    const mixed = fineGroupTargets([tab("fixa")], [{ type: "mista" }, { type: "fixa" }], 0);
    assert(eq(mixed, [{ kind: "new", idx: -1 }, { kind: "existing", idx: 0 }]), "LF-1405: [mista, fixa] with an empty fixa tab active: mista -> new tab, fixa -> the Fixa tab");

    const twoVar = fineGroupTargets([tab("fixa")], [{ type: "variavel" }, { type: "variavel" }], 0);
    assert(eq(twoVar, [{ kind: "adopt", idx: 0 }, { kind: "new", idx: -1 }]), "LF-1405: [variavel, variavel] with an empty fixa tab active: first adopts it, second gets a new tab");

    // MED-2: o índice guardado é limitado igual na pré-visualização e na aplicação.
    assert(fineClampActiveIdx(5, 2) === 1 && fineClampActiveIdx(-1, 2) === 0 && fineClampActiveIdx(undefined, 3) === 0 && fineClampActiveIdx(1, 3) === 1, "LF-1405: stored index is clamped to the existing tabs");
    const tabs = [tab("mista", "900,00€"), tab("mista", "950,00€")];
    const viaClamp = fineGroupTargets(tabs, [{ type: "mista" }], fineClampActiveIdx(9, tabs.length));
    assert(eq(viaClamp, [{ kind: "existing", idx: 1 }]), "LF-1405: an out-of-range stored index lands on the last tab, as the apply step does");
}

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nall assertions passed");
