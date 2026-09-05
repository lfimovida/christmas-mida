// LF-1136 — o NIF dos simuladores públicos é opcional: vazio passa, mas quando
// preenchido continua a ter de ser um NIF válido (9 dígitos, ou 5–20
// alfanuméricos se estrangeiro). Os textos do campo são únicos para os cinco
// simuladores.
import test from "node:test";
import assert from "node:assert/strict";
import { validateNIF } from "../../resources/js/Utils/nifValidation.js";
import { PUBLIC_NIF_CAPTION, PUBLIC_NIF_PLACEHOLDER, PUBLIC_NIF_TITLE } from "../../resources/js/Utils/publicNif.js";

test("sem NIF, o campo opcional não bloqueia a simulação", () => {
    assert.equal(validateNIF("", false, true), null);
    assert.equal(validateNIF(undefined, false, true), null);
    assert.equal(validateNIF(null, true, true), null);
    // por omissão o helper trata o NIF como opcional
    assert.equal(validateNIF(""), null);
    // só espaços é o mesmo que vazio (revisão 05/09)
    assert.equal(validateNIF("   ", false, true), null);
    assert.equal(validateNIF("   ", false, false), "O NIF é obrigatório.");
});

test("sem NIF, só quando é obrigatório é que dá erro", () => {
    assert.equal(validateNIF("", false, false), "O NIF é obrigatório.");
});

test("com NIF preenchido, o formato continua a ser exigido", () => {
    assert.equal(validateNIF("512345678", false, true), null);
    assert.equal(validateNIF("12345", false, true), "O NIF deve ter exatamente 9 dígitos.");
    assert.equal(validateNIF("5123456789", false, true), "O NIF deve ter exatamente 9 dígitos.");
    assert.equal(validateNIF("51234567A", false, true), "O NIF deve ter exatamente 9 dígitos.");
});

test("NIF estrangeiro: 5 a 20 caracteres alfanuméricos", () => {
    assert.equal(validateNIF("AB123456789", true, true), null);
    assert.equal(validateNIF("AB12", true, true), "O NIF estrangeiro deve ter pelo menos 5 caracteres.");
    assert.equal(validateNIF("A".repeat(21), true, true), "O NIF estrangeiro não pode ter mais de 20 caracteres.");
    assert.equal(validateNIF("AB-123", true, true), "O NIF estrangeiro deve conter apenas letras e números.");
});

test("o campo diz «Opcional» e explica porque pede o NIF", () => {
    assert.equal(PUBLIC_NIF_TITLE, "NIF do Tomador (opcional)");
    assert.equal(PUBLIC_NIF_PLACEHOLDER, "Opcional");
    assert.equal(PUBLIC_NIF_CAPTION, "Opcional — clientes Real Vida podem ter condições especiais");
});
