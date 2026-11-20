// LF-1819 — validação de 13/11 (Francisco): o separador do browser dizia
// «Comissões» em «Prémios em atraso», «Comissões a guardar» e «Gestão de
// Cancelados»; no editor dos saldos iniciais a ajuda era técnica
// («users.opening_retention_fund», «`imported` no ledger»), lia-se
// «dívida eSaldos» e gravar não mostrava confirmação à vista.
//
// Correr: `node tests/js/comissoesTitulosESaldosIniciais.test.mjs`
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const ler = (p) => readFileSync(join(ROOT, "resources/js", p), "utf8");

test("o layout passa documentTitle ao <Head>, com a área como recurso", () => {
    const generic = ler("Layouts/GenericResponsibilityLayout.jsx");
    assert.match(generic, /<Head title=\{documentTitle \|\| headerTitle\} \/>/);
    const comissoes = ler("Layouts/ComissoesLayout.jsx");
    assert.match(comissoes, /documentTitle=\{documentTitle\}/);
    assert.match(comissoes, /headerTitle="Comissões"/, "o cabeçalho visível continua «Comissões»");
});

for (const [page, title] of [
    ["Pages/Comissoes/OverdueReport.jsx", 'documentTitle="Prémios em atraso"'],
    ["Pages/Comissoes/AGuardar.jsx", 'documentTitle="Comissões a guardar"'],
    ["Pages/Comissoes/CancellationDebt.jsx", "documentTitle={`Gestão de Cancelados — ${agent.name}`}"],
]) {
    test(`${page}: separador com o nome da página`, () => {
        assert.ok(ler(page).includes(title), title);
    });
}

test("saldos iniciais: ajuda sem nomes técnicos, sem «eSaldos», confirmação no próprio cartão", () => {
    const src = ler("Pages/Comissoes/CancellationDebt.jsx");
    assert.ok(!src.includes("users.opening_retention_fund"));
    assert.ok(!src.includes("`imported`"));
    assert.ok(src.includes("para a dívida e{' '}"), "espaço explícito antes de «Saldos dos Cancelados»");
    assert.ok(!src.includes('className="text-xs ml-1">Saldos dos Cancelados'));
    assert.ok(src.includes("setOpeningMsg('Saldos iniciais guardados.')"));
    assert.ok(src.includes("setOpeningMsg('Sem alterações: os saldos iniciais ficam como estavam.')"));
    assert.match(src, /openingMsg && !editOpening && \(\s*<div role="status"/);
});
