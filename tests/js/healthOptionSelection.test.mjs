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

if (failures > 0) {
    console.error(`\n${failures} assertion(s) failed`);
    process.exit(1);
}
console.log("\nAll health-option mutual-exclusion assertions passed.");
