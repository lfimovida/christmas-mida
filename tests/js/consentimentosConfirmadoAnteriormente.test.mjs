// LF-1819 — validação de 13/11: em Administração → Consentimentos de marketing,
// o pedido novo de um email já confirmado passava a «Ativo» (LF-1648), mas a
// nota «Confirmado anteriormente» não aparecia: o servidor mandava
// confirmed_earlier e o ecrã ignorava-o. Os CSV: tests/Feature/MarketingConsentRegisterAlreadyConfirmedTest.php.
//
// Correr: `node tests/js/consentimentosConfirmadoAnteriormente.test.mjs`
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const src = readFileSync(join(ROOT, "resources/js/Pages/Admin/MarketingConsents.jsx"), "utf8");

test("a linha que herda mostra «Confirmado anteriormente» por baixo do estado", () => {
    assert.match(src, /<StatusBadge status=\{c\.status\} \/>\s*\{\/\*[\s\S]*?\*\/\}\s*\{c\.confirmed_earlier && \(\s*<div[^>]*>Confirmado anteriormente<\/div>/);
});
