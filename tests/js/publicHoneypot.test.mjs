// LF-100805 — o honeypot dos simuladores públicos de seguros.
//
//   node --test tests/js/publicHoneypot.test.mjs
//
// O servidor recusa um pedido com `website` preenchido. Isto garante o outro
// lado: o simulador público envia SEMPRE o campo (vazio para uma pessoa), e o
// interno nunca o envia.
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { withHoneypot, HONEYPOT_FIELD_ID } from "../../resources/js/lib/publicHoneypot.js";

const docWith = (value) => ({
    getElementById: (id) => (id === HONEYPOT_FIELD_ID ? { value } : null),
});

test("o público envia o campo vazio quando uma pessoa preenche o formulário", () => {
    assert.deepEqual(withHoneypot({ capital: 1 }, true, docWith("")), { capital: 1, website: "" });
});

test("o público envia o que um robô escreveu no campo", () => {
    assert.equal(withHoneypot({}, true, docWith("http://spam")).website, "http://spam");
});

test("sem o campo na página, o público envia vazio (nunca rebenta)", () => {
    assert.deepEqual(withHoneypot({ a: 1 }, true, { getElementById: () => null }), { a: 1, website: "" });
});

test("o interno nunca envia o campo", () => {
    const body = { capital: 1 };
    assert.equal(withHoneypot(body, false, docWith("x")), body);
    assert.equal("website" in withHoneypot(body, false, docWith("x")), false);
});

test("o corpo original não é alterado", () => {
    const body = { capital: 1 };
    withHoneypot(body, true, docWith("x"));
    assert.deepEqual(body, { capital: 1 });
});

for (const simulator of ["VP", "VH", "Health", "PersonalAccidents"]) {
    test(`Simulator${simulator}: o 200 sem cotação termina antes de mostrar resultados ou registar uma conversão`, () => {
        const file = new URL(`../../resources/js/Components/Simulator/Simulator${simulator}.jsx`, import.meta.url);
        const source = readFileSync(file, "utf8");
        assert.match(source, /await response\.json\(\);\s*if \(isPublic && response\.ok && result\.success === true && result\.data === null\) \{\s*setLoading\(false\);\s*return;\s*\}/);
    });
}
