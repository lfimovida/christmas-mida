// LF-1406 — as caixas das Definições de Email abrem colapsadas e abrem uma a uma.
//
//   node tests/js/emailSettingsCollapsed.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { initialExpanded, toggleExpanded } from "../../resources/js/lib/emailSettingsExpanded.js";

const CATS = ["credit", "insurance", "academy"];

test("por defeito nenhuma caixa está expandida", () => {
    const s = initialExpanded();
    for (const c of CATS) assert.notEqual(Boolean(s[c]), true);
});

test("expandir uma caixa não expande as outras", () => {
    const s = toggleExpanded(initialExpanded(), "insurance");
    assert.equal(s.insurance, true);
    assert.notEqual(Boolean(s.credit), true);
    assert.notEqual(Boolean(s.academy), true);
});

test("voltar a clicar colapsa só essa caixa", () => {
    let s = toggleExpanded(toggleExpanded(initialExpanded(), "credit"), "insurance");
    s = toggleExpanded(s, "credit");
    assert.equal(Boolean(s.credit), false);
    assert.equal(s.insurance, true);
});

test("a página usa o estado inicial colapsado e não volta a expandir tudo", () => {
    const src = readFileSync(new URL("../../resources/js/Pages/Admin/EmailSettings.jsx", import.meta.url), "utf8");
    assert.match(src, /useState\(initialExpanded\(\)\)/);
    assert.match(src, /toggleExpanded\(prev, category\)/);
    assert.doesNotMatch(src, /expanded\[cat\]\s*=\s*true/);
});
