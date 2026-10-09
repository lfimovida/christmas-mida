import test from "node:test";
import assert from "node:assert/strict";
import { formatMoneyPt, formatNumberPt, formatCountPt, pluralise } from "../../resources/js/lib/formatPt.js";

test("dinheiro: 4 dígitos agrupam (armadilha do Intl pt-PT)", () => {
    assert.equal(formatMoneyPt(5229.48), "5.229,48 €");
});
test("dinheiro: 6 dígitos e mais", () => {
    assert.equal(formatMoneyPt(2873189.34), "2.873.189,34 €");
    assert.equal(formatMoneyPt(655154), "655.154,00 €");
});
test("dinheiro: pequeno, negativo, string, vazio", () => {
    assert.equal(formatMoneyPt(0), "0,00 €");
    assert.equal(formatMoneyPt(-1400.5), "-1.400,50 €");
    assert.equal(formatMoneyPt("1234.5"), "1.234,50 €");
    assert.equal(formatMoneyPt(null), "—");
});
test("números: eixo sem en-US", () => {
    assert.equal(formatNumberPt(1400), "1.400");
    assert.equal(formatNumberPt(1234.5, { min: 2, max: 2 }), "1.234,50");
});
test("contagens sem zero à esquerda", () => {
    assert.equal(formatCountPt("014"), "14");
    assert.equal(formatCountPt(7), "7");
});
test("plural", () => {
    assert.equal(pluralise(1, "apólice", "apólices"), "1 apólice");
    assert.equal(pluralise(0, "apólice", "apólices"), "0 apólices");
    assert.equal(pluralise(2, "proposta", "propostas"), "2 propostas");
    assert.equal(pluralise(1200, "lead", "leads"), "1.200 leads");
});

import { unpadCount } from "../../resources/js/lib/formatPt.js";
test("unpadCount", () => {
    assert.equal(unpadCount("014"), "14");
    assert.equal(unpadCount("000"), "0");
    assert.equal(unpadCount("3/10"), "3/10");
    assert.equal(unpadCount(7), 7);
});

import { formatPercentPt } from "../../resources/js/lib/formatPt.js";
test("percentagens com vírgula", () => {
    assert.equal(formatPercentPt(12.5), "12,5%");
    assert.equal(formatPercentPt(73), "73%");
    assert.equal(formatPercentPt(null), "—");
});
test("dinheiro tem sempre 2 casas; null conta como 0 nas contagens", () => {
    assert.equal(formatMoneyPt(5229.4), "5.229,40 €");
    assert.equal(formatCountPt(null), "0");
    assert.equal(formatCountPt(undefined), "0");
    assert.equal(pluralise(undefined, "apólice", "apólices"), "0 apólices");
    assert.equal(unpadCount("1234"), "1.234");
});
