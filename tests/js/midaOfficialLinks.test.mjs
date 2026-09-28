import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import { opensInNewTab } from "../../resources/js/lib/midaLinks.js";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

/**
 * The previous version of this file only scanned MidaMessage.jsx for the strings
 * target="_blank" and rel="noopener noreferrer". That passes whether the attributes are
 * applied to every link or only to the right ones — so it stayed green while internal
 * /processos/detalhe/{id} links (which Mida's own prompt tells it to emit) were being
 * forced out of Inertia into full page loads. The decision now lives in a function, and
 * these exercise the decision rather than the spelling.
 */

test("links externos abrem isolados num novo separador", () => {
    assert.equal(opensInNewTab("https://files.diariodarepublica.pt/1s/2026/09/a.pdf"), true);
    assert.equal(opensInNewTab("http://www.impic.pt/lista"), true);
    assert.equal(opensInNewTab("HTTPS://WWW.ASF.COM.PT/x"), true, "o esquema pode vir em maiúsculas");
    assert.equal(opensInNewTab("//www.bportugal.pt/x"), true, "o protocolo-relativo também sai do site");
});

test("links internos ficam dentro da aplicação", () => {
    assert.equal(opensInNewTab("/processos/detalhe/123"), false);
    assert.equal(opensInNewTab("/imobiliario/12"), false);
    assert.equal(opensInNewTab("#seccao"), false);
    assert.equal(opensInNewTab("?filtro=1"), false);
});

test("valores em falta ou estranhos não rebentam nem abrem separador", () => {
    assert.equal(opensInNewTab(undefined), false);
    assert.equal(opensInNewTab(null), false);
    assert.equal(opensInNewTab(""), false);
    assert.equal(opensInNewTab("   "), false);
    assert.equal(opensInNewTab("mailto:geral@lfimovida.pt"), false);
});

test("o componente aplica a decisão em vez de marcar todos os links", () => {
    const source = readFileSync(
        join(ROOT, "resources", "js", "Components", "Mida", "MidaMessage.jsx"),
        "utf8",
    );

    assert.match(source, /opensInNewTab\(/, "o componente deve decidir através do helper");
    assert.doesNotMatch(
        source,
        /<a\s+\{\.\.\.props\}\s+target="_blank"/,
        'target="_blank" não pode voltar a ser aplicado a todos os links',
    );
    assert.match(source, /rel: "noopener noreferrer"/);
});
