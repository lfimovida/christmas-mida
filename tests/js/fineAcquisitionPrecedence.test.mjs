// LF-100451 — o valor de aquisição do PEDIDO prevalece sobre o da FINE, e um
// mapa com um valor que já não é o do pedido é assinalado.
//
//   node tests/js/fineAcquisitionPrecedence.test.mjs

import { fineAcquisitionConflict } from "../../resources/js/lib/fineReview.js";
import { simAcquisitionDrift, simApplyAcquisition, simBlankScenario } from "../../resources/js/lib/simulationMap.js";

let failures = 0;
function assert(cond, msg) {
    if (!cond) { console.error("  FAIL:", msg); failures++; } else { console.log("  ok:", msg); }
}

// ---- conflito FINE x pedido ----
const c = fineAcquisitionConflict("155000,00€", "90000.00");
assert(c && c.fine === "155000,00€" && c.process === "90000,00€", "FINE 155 000 vs pedido 90 000 → conflito com os dois valores");
assert(fineAcquisitionConflict("90000,00€", "90000.00") === null, "FINE igual ao pedido → sem conflito");
assert(fineAcquisitionConflict("90000,00€", "90000") === null, "mesmo valor, formato diferente → sem conflito");
assert(fineAcquisitionConflict("155000,00€", "") === null, "pedido sem valor → a FINE aplica-se (sem conflito)");
assert(fineAcquisitionConflict("155000,00€", null) === null, "pedido null → sem conflito");
assert(fineAcquisitionConflict("90000,10€", "90000.00") !== null, "diferença de 10 cêntimos conta");

// ---- mapa desatualizado ----
const s = simBlankScenario(0, "", false, "90000.00");
assert(simAcquisitionDrift([s], "90000.00").length === 0, "mapa recém-criado com o valor do pedido → sem desvio");
assert(simAcquisitionDrift([s], "").length === 0, "pedido sem valor → sem desvio");
const stale = JSON.parse(JSON.stringify(s));
stale.expenses.valorAquisicao[1] = "155000,00€";
const drift = simAcquisitionDrift([s, stale], "90000.00");
assert(drift.length === 1 && drift[0].scenarioIdx === 1 && drift[0].col === 1, "uma coluna com 155 000 → um desvio, na coluna certa");
const changed = simAcquisitionDrift([s], "100000.00");
assert(changed.length === s.banks.length, "valor do pedido mudou depois → todas as colunas gravadas ficam assinaladas");
const blank = JSON.parse(JSON.stringify(s));
blank.expenses.valorAquisicao[0] = "";
assert(simAcquisitionDrift([blank], "100000.00").length === s.banks.length - 1, "célula vazia não conta como desatualizada");

const fixed = simApplyAcquisition([s, stale], "90000.00");
assert(simAcquisitionDrift(fixed, "90000.00").length === 0, "«usar o do pedido» limpa o desvio");
assert(fixed[0] === s, "cenário sem desvio mantém a referência");
assert(fixed[1].expenses.valorAquisicao[1] === "90000,00€", "coluna corrigida fica no formato do mapa");
assert(stale.expenses.valorAquisicao[1] === "155000,00€", "não muta o original");

const transfer = simBlankScenario(0, "", true, "90000.00");
transfer.expenses.valorAquisicao[0] = "120000,00€";
assert(transfer.banks[0].toUpperCase().includes("ATUAL"), "âncora: a 1.ª coluna da Transferência é a ATUAL");
assert(simAcquisitionDrift([transfer], "90000.00").length === 0, "coluna ATUAL com outro valor não é desvio");
transfer.expenses.valorAquisicao[1] = "155000,00€";
assert(simAcquisitionDrift([transfer], "90000.00").length === 1, "outra coluna da Transferência continua a contar");
assert(simApplyAcquisition([transfer], "90000.00")[0].expenses.valorAquisicao[0] === "120000,00€", "«usar o do pedido» não toca na ATUAL");

if (failures) { console.error(`${failures} falhas`); process.exit(1); }
