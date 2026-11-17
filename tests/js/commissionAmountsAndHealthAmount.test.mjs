// LF-1614: os campos em euros de CommissionSettings usam o parser pt-PT («250.000» = 250000).
// LF-1613: o montante do SimulatorHealth chega a formData.amount (MonetaryInput não emite `name`).
// Correr: node --test tests/js/commissionAmountsAndHealthAmount.test.mjs
import assert from "node:assert";
import { test } from "node:test";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

test("CommissionSettings: os 3 campos em euros usam o parser de dinheiro, as taxas não", () => {
    const src = read("resources/js/Pages/Admin/CommissionSettings.jsx");
    assert.match(src, /import \{ normalizeMoneyString \} from "@\/lib\/moneyString"/);
    assert.match(src, /const parse = money \? normalizeMoneyString : normalizeRate/);
    assert.match(src, /let canonical = parse\(draft\)/);
    for (const label of ["Limiar de qualificação", "API necessário", "Meta anual"]) {
        const i = src.indexOf(`label="${label}"`);
        assert.ok(i > 0, label);
        const tag = src.slice(i, src.indexOf("/>", i));
        assert.match(tag, /\bmoney\b/, label);
    }
    const withMoney = src.match(/\n\s+money\n/g) ?? [];
    assert.strictEqual(withMoney.length, 3);
});

test("SimulatorHealth: o montante liga-se a formData.amount sem depender de e.target.name", () => {
    const src = read("resources/js/Components/Simulator/SimulatorHealth.jsx");
    const i = src.indexOf("<MonetaryInput");
    const tag = src.slice(i, src.indexOf("/>", i));
    assert.doesNotMatch(tag, /onChange=\{handleInputChange\}/);
    assert.match(tag, /amount: e\.target\.value/);
});
