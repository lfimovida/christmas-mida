// Seleção de formandos de uma turma (LF-100252) — lógica pura, corre em node:
//
//   node tests/js/academyTraineePicker.test.mjs
//
// A primeira versão filtrava com `includes` sobre «nome email» em minúsculas:
// «joao» não encontrava «João» e «Tiago Teixeira» não encontrava «Tiago João
// Ribeiro Teixeira». Também confirma que a página usa este filtro, para que o
// teste não passe sobre uma função que ninguém chama.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import {
    filterTraineesForPicker,
    traineeEmail,
    traineeLabel,
} from "../../resources/js/lib/academyTraineePicker.js";

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

const tiago = { id: 1, user: { name: "Tiago João Ribeiro Teixeira", email: "tiago.teixeira@invalid.example" } };
const ines = { id: 2, user: null, candidate: { nome_completo: "Inês Conceição", email: "ines.c@invalid.example" } };
const rui = { id: 3, user: { name: "Rui Matos", email: "rui.matos@invalid.example" } };
const all = [tiago, ines, rui];
const ids = (list) => list.map((t) => t.id);

test("empty search keeps every trainee", () => {
    assert.deepEqual(ids(filterTraineesForPicker(all, "")), [1, 2, 3]);
    assert.deepEqual(ids(filterTraineesForPicker(all, "   ")), [1, 2, 3]);
});

test("first name + surname finds a trainee with middle names", () => {
    assert.deepEqual(ids(filterTraineesForPicker(all, "Tiago Teixeira")), [1]);
});

test("accents and case are ignored both ways", () => {
    assert.deepEqual(ids(filterTraineesForPicker(all, "joao")), [1]);
    assert.deepEqual(ids(filterTraineesForPicker(all, "INES conceicao")), [2]);
    assert.deepEqual(ids(filterTraineesForPicker(all, "Rúi")), [3]);
});

test("email matches, candidate data is the fallback", () => {
    assert.deepEqual(ids(filterTraineesForPicker(all, "rui.matos@")), [3]);
    assert.deepEqual(ids(filterTraineesForPicker(all, "ines.c")), [2]);
    assert.equal(traineeLabel(ines), "Inês Conceição");
    assert.equal(traineeEmail(ines), "ines.c@invalid.example");
});

test("no match is an empty list, not everyone", () => {
    assert.deepEqual(ids(filterTraineesForPicker(all, "Zacarias")), []);
});

test("Academy/Classes/Show.jsx filters with filterTraineesForPicker", () => {
    const here = dirname(fileURLToPath(import.meta.url));
    const src = readFileSync(join(here, "../../resources/js/Pages/Academy/Classes/Show.jsx"), "utf8");
    assert.match(src, /import \{[^}]*filterTraineesForPicker[^}]*\} from '@\/lib\/academyTraineePicker'/);
    assert.match(src, /filterTraineesForPicker\(availableTrainees, traineeSearch\)/);
    assert.doesNotMatch(src, /toLowerCase\(\)\.includes\(q\)/);
});

console.log(`academyTraineePicker: ${passed} passed`);
