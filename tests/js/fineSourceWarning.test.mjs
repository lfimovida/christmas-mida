// LF-100447 — aviso do diálogo de revisão da FINE quando o texto veio de OCR/imagens.
//
//   node tests/js/fineSourceWarning.test.mjs

import { fineSourceWarning } from "../../resources/js/lib/fineReview.js";
import { loadComponent, renderPage, plain } from "./renderPage.mjs";

const Warning = await loadComponent("Components/ProcessManagement/FineSourceWarning.jsx");

let failures = 0;
function assert(cond, msg) {
    if (!cond) { console.error("  FAIL:", msg); failures++; } else { console.log("  ok:", msg); }
}

const ocr = fineSourceWarning("ocr", false);
const weak = fineSourceWarning("ocr", true);
const vision = fineSourceWarning("vision", false);

assert(typeof ocr === "string" && ocr.includes("OCR") && ocr.includes("Confirma"), "OCR shows the pt-PT warning");
assert(typeof weak === "string" && weak !== ocr && weak.includes("fraca"), "a weak OCR gets a stronger, different warning");
assert(typeof vision === "string" && vision.includes("imagens"), "images get their own warning");
assert(fineSourceWarning("text", false) === null, "text-layer FINEs show nothing");
assert(fineSourceWarning(undefined, false) === null, "an old response without source shows nothing");
assert(fineSourceWarning("text", true) === null, "low quality alone never shows a warning for text");

const okHtml = renderPage(Warning, { source: "ocr", lowQuality: false });
assert(okHtml.includes('data-testid="fine-source-warning"') && plain(okHtml).includes("reconhecimento de texto"), "component renders the OCR warning");
assert(okHtml.includes("bg-amber-50") && !okHtml.includes("bg-red-50"), "a clean OCR warning is amber");
const weakHtml = renderPage(Warning, { source: "ocr", lowQuality: true });
assert(weakHtml.includes("bg-red-50") && plain(weakHtml).includes("fraca"), "a weak OCR warning is red and stronger");
assert(!renderPage(Warning, { source: "text", lowQuality: false }).includes("fine-source-warning"), "component renders nothing for a text-layer FINE");
assert(renderPage(Warning, { source: "vision", lowQuality: true }).includes("bg-amber-50"), "images never get the red OCR style");

if (failures > 0) { console.error(`\n${failures} assertion(s) failed`); process.exit(1); }
console.log("\nall assertions passed");
