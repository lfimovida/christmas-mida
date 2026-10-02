// LF-100447 — aviso do diálogo de revisão da FINE quando o texto veio de OCR/imagens.
// Uma só mensagem (André, 01/10); nada para uma FINE lida da camada de texto.
//
//   node tests/js/fineSourceWarning.test.mjs

import { readFileSync } from "node:fs";
import { fineSourceWarning } from "../../resources/js/lib/fineReview.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";

const Warning = await loadComponent("Components/ProcessManagement/FineSourceWarning.jsx");

let failures = 0;
function assert(cond, msg) {
    if (!cond) { console.error("  FAIL:", msg); failures++; } else { console.log("  ok:", msg); }
}

const TITLE = "Atenção: esta FINE foi lida a partir de imagem e pode ter números errados.";
const BODY = "Confira todos os valores com o documento antes de aplicar. Se houver dúvidas, peça ao banco a FINE original.";

for (const source of ["ocr", "vision"]) {
    const w = fineSourceWarning(source);
    assert(w && w.title === TITLE && w.body === BODY, `${source}: the approved wording, exactly`);
    const html = renderPage(Warning, { source });
    assert(html.includes('data-testid="fine-source-warning"'), `${source}: the notice is rendered`);
    assert(/<p class="font-bold">/.test(html) && html.includes(TITLE), `${source}: the title is bold`);
    assert(plain(html).includes(BODY), `${source}: the body is rendered`);
}
assert(fineSourceWarning("ocr").title === fineSourceWarning("vision").title, "one message for every non-text source");
assert(fineSourceWarning("text") === null, "text-layer FINEs show nothing");
assert(fineSourceWarning(undefined) === null, "an old response without source shows nothing");
assert(!renderPage(Warning, { source: "text" }).includes("fine-source-warning"), "component renders nothing for a text-layer FINE");
assert(!/principalmente as tabelas/.test(TITLE + BODY), "no «principalmente as tabelas»");

// A ligação à página: sem isto, o aviso podia sair do ecrã com tudo verde.
const detail = readFileSync(new URL("../../resources/js/Pages/ProcessManagement/Detail.jsx", import.meta.url), "utf8");
assert(/source: data\?\.source \|\| 'text'/.test(detail), "Detail keeps the response's source in the review state");
assert(/<FineSourceWarning source=\{fineReview\.source\} \/>/.test(detail), "Detail renders the notice from that state");
const dialog = detail.indexOf("{fineReview && (");
assert(dialog > 0 && detail.indexOf("<FineSourceWarning", dialog) > dialog
    && detail.indexOf("<FineSourceWarning", dialog) < detail.indexOf("Banco desta FINE", dialog), "the notice sits at the top of the review dialog, above the bank selector");

if (failures > 0) { console.error(`\n${failures} assertion(s) failed`); process.exit(1); }
console.log("\nall assertions passed");
