// Área do Formando — esquema dos links externos (LF-100495, auditoria #39):
//
//   node tests/js/academyTraineeDocumentLinkScheme.test.mjs
//
// A página "Documentos" do formando punha o url guardado direto no href. O React
// 18 não bloqueia javascript:, por isso só http(s) pode ir para o href; o resto
// passa pela rota do servidor (que o recusa). Testa a função e a página.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { isWebUrl } from "../../resources/js/Utils/webUrl.js";

const here = dirname(fileURLToPath(import.meta.url));
const page = readFileSync(join(here, "../../resources/js/Pages/Academy/Trainee/Documents.jsx"), "utf8");

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log("  ok -", name);
}

test("http and https links are web links", () => {
    assert.equal(isWebUrl("https://example.test/manual"), true);
    assert.equal(isWebUrl("http://example.test"), true);
    assert.equal(isWebUrl("HTTPS://EXAMPLE.TEST"), true);
});

test("other schemes are not", () => {
    for (const url of [
        "javascript://example.test/%0aalert(document.domain)",
        "javascript:alert(1)",
        " javascript:alert(1)",
        "data:text/html,<script>alert(1)</script>",
        "vbscript:msgbox(1)",
        "//example.test",
        "",
        null,
        undefined,
    ]) {
        assert.equal(isWebUrl(url), false, `${String(url)} aceite`);
    }
});

test("the trainee documents page only puts a checked url in the href", () => {
    assert.match(page, /import \{ isWebUrl \} from "@\/Utils\/webUrl"/);
    const line = page.split("\n").find((l) => l.includes("const viewHref"));
    assert.ok(line, "viewHref em falta");
    assert.match(line, /isWebUrl\(doc\.url\)\s*\?\s*doc\.url/, "viewHref usa doc.url sem isWebUrl");
});

console.log(`academyTraineeDocumentLinkScheme: ${passed} passed`);
