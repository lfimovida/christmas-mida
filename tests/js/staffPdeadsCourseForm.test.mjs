// LF-1411 — verificação de fonte da secção «Curso PDEADS» da ficha:
//
//   node tests/js/staffPdeadsCourseForm.test.mjs
//
// Estava dentro do <form> principal: o Enter na data submetia a ficha inteira
// (PUT /equipa/{id}) e o curso nunca era gravado. Tem de ter o seu próprio
// <form onSubmit={save}>, fora do da ficha (formulários aninhados não são HTML).
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const src = readFileSync(join(here, "../../resources/js/Pages/Staff/Edit.jsx"), "utf8");

let passed = 0;
function test(name, fn) { fn(); passed++; console.log("  ok -", name); }

const sectionStart = src.indexOf("const PdeadsCourseSection");
const sectionEnd = src.indexOf("const PersonalInformationForm");
const section = src.slice(sectionStart, sectionEnd);
const mainOpen = src.indexOf('<form onSubmit={handleSubmit}');
const mainClose = src.indexOf("</form>", mainOpen);
const usage = src.indexOf("<PdeadsCourseSection userId");

test("a secção tem o seu próprio <form onSubmit={save}> e o botão é submit", () => {
    assert.ok(section.includes("<form onSubmit={save}"));
    assert.ok(section.includes('<PrimaryButton type="submit"'));
    assert.ok(section.includes("e?.preventDefault()"));
});
test("a secção é desenhada FORA do <form> principal da ficha", () => {
    assert.ok(mainOpen > 0 && mainClose > mainOpen && usage > mainClose);
});
test("a data é opcional (sem asterisco) e o máximo é a data local, não UTC", () => {
    assert.ok(section.includes("optional"));
    assert.ok(!section.includes("toISOString"));
    assert.ok(section.includes("format(new Date(), 'yyyy-MM-dd')"));
});
console.log(`${passed} ok`);
