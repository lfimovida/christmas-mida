// LF-1819 — validação de 13/11 (ponto 9): gravar o Perfil mostrava DUAS
// confirmações («Guardado.» junto ao botão + o toast «Perfil atualizado com
// sucesso!»). E (versão de 3/11) um pedido de email novo não se podia cancelar.
// A parte do servidor (cancel_pending_email) está em tests/Feature/ProfileTest.php.
//
// Correr: `node tests/js/perfilUmaMensagemECancelarEmail.test.mjs`
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const src = readFileSync(join(ROOT, "resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx"), "utf8");

test("uma só confirmação: sem «Guardado.» ao lado do botão", () => {
    assert.ok(!src.includes(">Guardado.<"));
    assert.ok(!src.includes("recentlySuccessful"));
    assert.ok(src.includes("message: 'Perfil atualizado com sucesso!'"), "âncora: o toast continua");
});

test("com um estado do servidor (link enviado, limite, falha) não sai o toast «Perfil atualizado»", () => {
    assert.match(src, /onSuccess: \(page\) => \{[\s\S]*?if \(page\?\.props\?\.status\) return;[\s\S]*?handleToast\(\{/);
});

test("pedido de email novo: botão para cancelar, que manda os valores atuais da conta", () => {
    assert.ok(src.includes("Cancelar a mudança de email"));
    assert.match(src, /router\.patch\(route\('profile\.update'\), \{\s*name: user\.name,\s*email: user\.email,[\s\S]*?cancel_pending_email: true,/);
    assert.ok(src.includes("status === 'pending-email-cancelled'"));
});
