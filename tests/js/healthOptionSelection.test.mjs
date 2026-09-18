// Pure-logic test for the health simulator's mutual-exclusion rule (LF-213).
// The repo has no JS test runner, so this runs directly under node and exits
// non-zero on the first failed assertion.
//
//   node tests/js/healthOptionSelection.test.mjs
//
// Keys are `${planType}-${coverageCode}-${capital}`. Two capitals of the same
// coverage are two values of one category and must be mutually exclusive.

import { toggleHealthOption, optionCategory } from "../../resources/js/lib/healthOptionSelection.js";

let failures = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error("  FAIL:", msg);
        failures++;
    } else {
        console.log("  ok:", msg);
    }
}
const sorted = (set) => Array.from(set).sort();

// optionCategory strips the trailing value.
assert(optionCategory("41-10-1000") === "41-10", "category is planType-code");
assert(optionCategory("41-10-2000") === "41-10", "same category for a different capital");
assert(optionCategory("41-11-1000") === "41-11", "different code = different category");

// Selecting one value in a category.
let s = toggleHealthOption(new Set(), "41-10-1000");
assert(sorted(s).join(",") === "41-10-1000", "select adds the option");

// Selecting a SECOND value in the SAME category replaces the first.
s = toggleHealthOption(s, "41-10-2000");
assert(s.has("41-10-2000") && !s.has("41-10-1000"), "same-category select is mutually exclusive");
assert(s.size === 1, "only one value per category survives");

// A value in a DIFFERENT coverage code coexists. NOTE: this asserts the CURRENT
// per-capital rule only. It is NOT a claim that all distinct coverages may be
// held together — cross-coverage exclusions (the RVS matrix) are out of scope
// here and, when specified, would tighten this, not contradict the per-capital
// exclusion above.
s = toggleHealthOption(s, "41-11-500");
assert(s.has("41-10-2000") && s.has("41-11-500"), "distinct coverage codes are independent under the per-capital rule");
assert(s.size === 2, "two coverages, two selections");

// Re-toggling an already-selected value removes it.
s = toggleHealthOption(s, "41-11-500");
assert(!s.has("41-11-500"), "re-toggle unselects");
assert(s.size === 1, "back to a single selection");

// Categories are plan-scoped: the same code under a different plan is separate.
let p = toggleHealthOption(new Set(["40-10-1000"]), "42-10-1000");
assert(p.has("40-10-1000") && p.has("42-10-1000"), "same code across plans is not the same category");

// Purity: the input set is not mutated.
const input = new Set(["41-10-1000"]);
const out = toggleHealthOption(input, "41-10-2000");
assert(input.has("41-10-1000") && input.size === 1, "input set is not mutated");
assert(out !== input, "returns a new set");

// LF-100172 — the REAL option keys of the "Completo" plan (tipo 41), captured
// from the Real Vida API through lf.outsmartis.dev on 02/09/2026
// (POST /publico/simular/saude, one insured aged 35). Francisco reported that
// ticking one coverage ticked "the ones below it"; with these keys every
// option is its own category except the two capitals of 42 (Ambulatório) and
// 43 (Estomatologia), so a toggle can never touch a different coverage.
const completoReal = [
    "41-4-0",     // MORTE POR ACIDENTE
    "41-17-0",    // CMP SAUDE 1
    "41-23-0",    // INTERNACIONAL (Segunda Opinião Médica Internacional)
    "41-36-0",    // CMP SAUDE 2
    "41-42-1000", // AMBULATÓRIO 1.000 €
    "41-42-2000", // AMBULATÓRIO 2.000 €
    "41-43-250",  // ESTOMATOLOGIA 250 €
    "41-43-500",  // ESTOMATOLOGIA 500 €
    "41-45-0",    // DENTINET
    "41-46-0",    // CONSULTAS
];
assert(new Set(completoReal).size === completoReal.length, "real keys are unique — no two rows share a checkbox state");

let real = toggleHealthOption(new Set(), "41-23-0");
assert(real.size === 1 && real.has("41-23-0"), "ticking INTERNACIONAL selects only INTERNACIONAL");
for (const k of completoReal) {
    if (k === "41-23-0") continue;
    assert(!real.has(k), `ticking INTERNACIONAL leaves ${k} untouched`);
}

// Ticking every single-value coverage in turn keeps all of them: nothing below
// is selected or cleared by its neighbour.
real = new Set();
for (const k of ["41-4-0", "41-17-0", "41-23-0", "41-36-0", "41-45-0", "41-46-0"]) {
    real = toggleHealthOption(real, k);
}
assert(real.size === 6, "six distinct single-value coverages coexist");

// The only exclusions are the two capitals of the same coverage.
real = toggleHealthOption(real, "41-42-1000");
real = toggleHealthOption(real, "41-42-2000");
assert(real.has("41-42-2000") && !real.has("41-42-1000"), "Ambulatório 2.000 replaces Ambulatório 1.000");
real = toggleHealthOption(real, "41-43-250");
real = toggleHealthOption(real, "41-43-500");
assert(real.has("41-43-500") && !real.has("41-43-250"), "Estomatologia 500 replaces Estomatologia 250");
assert(real.size === 8, "swapping a capital never disturbs the other coverages");

// A capital of "0" (Sem limite) and the plan prefix are never confused with
// the category: "41-4-0" and "41-42-0" would be different coverages.
assert(optionCategory("41-4-0") !== optionCategory("41-42-0"), "codes 4 and 42 are different categories");
assert(optionCategory("41-23-0") === "41-23", "Sem-limite capital 0 keeps the category planType-code");

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll health-option mutual-exclusion assertions passed.");
