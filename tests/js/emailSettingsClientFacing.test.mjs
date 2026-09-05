// LF-100152 — a lógica pura do ecrã de Definições de Email para os tipos que
// servem o cliente: quando é que uma configuração o inclui, e como se corrige
// uma que não inclui sem perder o que já estava gravado.
//
//   node --test "tests/js/*.test.mjs"

import test from "node:test";
import assert from "node:assert/strict";
import { reachesFormEmail, keepClientRecipient } from "../../resources/js/lib/emailSettingsClientFacing.js";

test("reachesFormEmail: só user_related/mixed com form_email chegam ao cliente", () => {
    assert.equal(reachesFormEmail("user_related", "form_email"), true);
    assert.equal(reachesFormEmail("mixed", "form_email"), true);

    // 'roles' e 'emails' ignoram o campo, mesmo que esteja gravado — é o caso
    // do LF-100152.
    assert.equal(reachesFormEmail("roles", "form_email"), false);
    assert.equal(reachesFormEmail("emails", "form_email"), false);
    assert.equal(reachesFormEmail("user_related", "creator_id"), false);
    assert.equal(reachesFormEmail("mixed", null), false);
    assert.equal(reachesFormEmail(undefined, undefined), false);
});

test("keepClientRecipient: devolve o mesmo objecto quando já está bem", () => {
    const ok = { recipient_type: "mixed", recipient_roles: ["CEO"], user_related_field: "form_email" };
    assert.equal(keepClientRecipient(ok), ok);
});

test("keepClientRecipient: «só funções» passa a Misto e mantém as funções como cópias", () => {
    const fixed = keepClientRecipient({
        recipient_type: "roles",
        recipient_roles: ["CreditManager"],
        recipient_emails: [],
        user_related_field: null,
    });
    assert.equal(fixed.recipient_type, "mixed");
    assert.equal(fixed.user_related_field, "form_email");
    assert.deepEqual(fixed.recipient_roles, ["CreditManager"]);
});

test("keepClientRecipient: «só emails» passa a Misto e mantém os emails", () => {
    const fixed = keepClientRecipient({
        recipient_type: "emails",
        recipient_roles: [],
        recipient_emails: ["copia@lf.pt"],
        user_related_field: null,
    });
    assert.equal(fixed.recipient_type, "mixed");
    assert.deepEqual(fixed.recipient_emails, ["copia@lf.pt"]);
    assert.equal(fixed.user_related_field, "form_email");
});

test("keepClientRecipient: user_related com outro campo volta a form_email sem mudar o tipo", () => {
    const fixed = keepClientRecipient({ recipient_type: "user_related", user_related_field: "creator_id" });
    assert.equal(fixed.recipient_type, "user_related");
    assert.equal(fixed.user_related_field, "form_email");
});
