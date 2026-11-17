// LF-1524 — aviso do diálogo de revisão da FINE quando a análise não leu o PDF
// até ao fim. Nada quando se leu tudo, nem para uma resposta antiga sem coverage.
//
//   node tests/js/fineCoverageWarning.test.mjs

import { readFileSync } from "node:fs";
import { fineCoverageWarning, FINE_COVERAGE_WARNING_BODY } from "../../resources/js/lib/fineReview.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";

const Warning = await loadComponent("Components/ProcessManagement/FineCoverageWarning.jsx");

let failures = 0;
function assert(cond, msg) {
    if (!cond) { console.error("  FAIL:", msg); failures++; } else { console.log("  ok:", msg); }
}

const partial = fineCoverageWarning({ pages_read: 45, pages_total: 87 });
assert(partial && partial.title === "Só foram lidas as páginas 1–45 de 87.", "partial read: the pages read and the total");
assert(partial && partial.body === FINE_COVERAGE_WARNING_BODY, "partial read: what to do next");
assert(fineCoverageWarning({ pages_read: 0, pages_total: 3 })?.title === "Só foi lida parte da página 1 de 3.", "not even page 1 whole");
assert(fineCoverageWarning({ pages_read: 87, pages_total: 87 }) === null, "everything read: nothing to say");
assert(fineCoverageWarning(null) === null && fineCoverageWarning(undefined) === null, "an old response without coverage shows nothing");
assert(fineCoverageWarning({ pages_read: "x", pages_total: 87 }) === null, "garbage shows nothing");

const html = renderPage(Warning, { coverage: { pages_read: 30, pages_total: 87 } });
assert(html.includes('data-testid="fine-coverage-warning"'), "the notice is rendered");
assert(plain(html).includes("Só foram lidas as páginas 1–30 de 87."), "with the title");
assert(!renderPage(Warning, { coverage: { pages_read: 87, pages_total: 87 } }).includes("fine-coverage-warning"), "renders nothing when all pages were read");

const detail = readFileSync(new URL("../../resources/js/Pages/ProcessManagement/Detail.jsx", import.meta.url), "utf8");
assert(/coverage: data\?\.coverage \|\| null/.test(detail), "Detail keeps the response's coverage in the review state");
const dialog = detail.indexOf("{fineReview && (");
const at = detail.indexOf("<FineCoverageWarning coverage={fineReview.coverage} />", dialog);
assert(dialog > 0 && at > dialog && at < detail.indexOf("Banco desta FINE", dialog), "the notice sits at the top of the review dialog");

if (failures > 0) { console.error(`\n${failures} assertion(s) failed`); process.exit(1); }
console.log("\nall assertions passed");
