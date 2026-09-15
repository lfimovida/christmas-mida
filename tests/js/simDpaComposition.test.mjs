// LF-100232 — composição da linha DPA por banco.
//
//   node tests/js/simDpaComposition.test.mjs
//
// A lista chega do servidor indexada pelo código canónico do banco; a coluna do
// mapa é texto livre ("Novo Banco", "caixa geral de depósitos"…), por isso a
// correspondência tem de ser canónica. Um banco sem composição, ou a coluna do
// empréstimo ATUAL, não mostra nada.

import {
    simDpaCompositionFor,
    simDpaPartsFromText,
    simDpaPartsToText,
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

const compositions = {
    UCI: ["Serviço de solicitadoria", "Casa Pronta"],
    NOVOBANCO: ["Formalização de escritura", "Ortogra", "DPA"],
    CGD: ["DPA"],
};

console.log("simDpaCompositionFor");
assert(eq(simDpaCompositionFor(compositions, "UCI"), ["Serviço de solicitadoria", "Casa Pronta"]), "exact code");
assert(eq(simDpaCompositionFor(compositions, "Novo Banco"), compositions.NOVOBANCO), "alias spelling matches canonically");
assert(eq(simDpaCompositionFor(compositions, "Caixa Geral de Depósitos"), ["DPA"]), "accented legal name matches");
assert(eq(simDpaCompositionFor(compositions, "BANKINTER"), []), "unknown bank → generic row (no hint)");
assert(eq(simDpaCompositionFor(compositions, "ATUAL"), []), "current-loan column never shows a composition");
assert(eq(simDpaCompositionFor(compositions, "CGD ATUAL"), []), "renamed current-loan column is still the baseline");
assert(eq(simDpaCompositionFor({}, "UCI"), []), "no compositions configured");
assert(eq(simDpaCompositionFor(null, "UCI"), []), "missing prop");
assert(eq(simDpaCompositionFor(compositions, ""), []), "blank column header");

console.log("simDpaPartsFromText / simDpaPartsToText");
assert(eq(simDpaPartsFromText("Registos prediais + documentos particulares"), ["Registos prediais", "documentos particulares"]), "splits on +");
assert(eq(simDpaPartsFromText("  DPA  ++  "), ["DPA"]), "trims and drops empty parts");
assert(eq(simDpaPartsFromText(""), []), "empty text → no parts");
assert(simDpaPartsToText(["Casa Pronta", "Serviço de solicitadoria"]) === "Casa Pronta + Serviço de solicitadoria", "joins with +");
assert(eq(simDpaPartsFromText(simDpaPartsToText(compositions.NOVOBANCO)), compositions.NOVOBANCO), "round-trips");

if (failures > 0) {
    console.error(`\n${failures} failure(s)`);
    process.exit(1);
}
console.log("\nall passed");
