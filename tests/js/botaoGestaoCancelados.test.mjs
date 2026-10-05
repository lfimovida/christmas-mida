// LF-1466 — o botão que abre a «Gestão de Cancelados» (dívida, fundo de retenção
// e «Total a Receber») chamava-se «Dívida Cancelados»: quem procurava o total a
// receber não clicava aí. Teste de texto sobre as duas listas e o manual.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const ler = (p) => readFileSync(join(ROOT, p), "utf8");

for (const f of [
    "resources/js/Components/Comissoes/FinancialCommissionList.jsx",
    "resources/js/Components/Comissoes/CEODebugCommissionList.jsx",
]) {
    test(`${f}: botão «Gestão de cancelados» com legenda`, () => {
        const src = ler(f);
        assert.match(src, /cancellation-debt\.page/, "âncora: o botão ainda aponta para a página");
        assert.match(src, /^\s*Gestão de cancelados$/m);
        assert.ok(src.includes('title="Dívida, fundo de retenção e total a receber"'));
        assert.ok(!src.includes("Dívida Cancelados"));
    });
}

test("manual de comissões financeiras usa o novo nome", () => {
    const md = ler("database/seeders/manual/comissoes-financeiras.md");
    assert.ok(md.includes("**Gestão de cancelados**"));
    assert.ok(!md.includes("Dívida Cancelados"));
});
