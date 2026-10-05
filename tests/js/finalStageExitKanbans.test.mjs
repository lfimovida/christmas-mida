// LF-100483 — sair de uma etapa final (Escriturado/Cancelado/Descontinuado)
// pede confirmação; o servidor recusa (422) sem `confirm_leave_final`.
// Teste de texto sobre os 5 kanbans de crédito e o detalhe, porque os dois
// defeitos que a revisão encontrou eram de ligação, não de lógica:
//   • o Completed.jsx (Concluídos — o kanban que tem os cartões finais) não
//     copiava `stage` para o cartão, logo nunca perguntava e todo o movimento
//     dava 422;
//   • recusar o diálogo dentro do modal do motivo saltava o `onFinish` e o
//     modal ficava preso em «A guardar…».
// Mais o comportamento da função partilhada, que se testa a sério.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const ler = (p) => readFileSync(join(ROOT, p), "utf8");

const { isLeavingFinalStage, FINAL_STAGES_NEEDING_EXIT_CONFIRMATION } = await import(
    pathToFileURL(join(ROOT, "resources/js/Utils/finalStages.js")).href
);

test("isLeavingFinalStage: só ao sair de Escriturado/Cancelado/Descontinuado", () => {
    assert.deepEqual(FINAL_STAGES_NEEDING_EXIT_CONFIRMATION, ["Escriturado", "Cancelado", "Descontinuado"]);
    assert.equal(isLeavingFinalStage("Escriturado", "Cancelado"), true);
    assert.equal(isLeavingFinalStage("Cancelado", "Escriturado"), true);
    assert.equal(isLeavingFinalStage("Escriturado", "Escriturado"), false);
    assert.equal(isLeavingFinalStage("Recusado RGPD", "Novo"), false);
    // O defeito do Completed.jsx: sem `stage` no cartão, nunca pergunta.
    assert.equal(isLeavingFinalStage(undefined, "Cancelado"), false);
});

const KANBANS = ["Stage", "CreditManager", "Issuer", "Priority", "Completed"];

for (const name of KANBANS) {
    const file = `resources/js/Pages/ProcessManagement/${name}.jsx`;

    test(`${name}.jsx: o cartão leva a etapa real do processo`, () => {
        const src = ler(file);
        const toCard = src.match(/stage:\s*proposal\.stage\b/g) || [];
        assert.ok(toCard.length >= 1, `${file} não copia proposal.stage para o cartão`);
    });

    test(`${name}.jsx: patchStage pergunta antes de sair de uma etapa final e envia a flag`, () => {
        const src = ler(file);
        const body = src.slice(src.indexOf("const patchStage = "), src.indexOf("const confirmCancelReason"));
        assert.ok(body.length > 0, "patchStage não encontrado");
        assert.match(body, /isLeavingFinalStage\(consultant\.stage, newStage\)/);
        assert.match(body, /window\.confirm\(leaveFinalStageMessage\(consultant\.stage\)\)/);
        assert.match(body, /confirm_leave_final: true/);
    });

    test(`${name}.jsx: recusar o diálogo corre onFinish (o modal não fica em «A guardar…») e fecha-o`, () => {
        const src = ler(file);
        const body = src.slice(src.indexOf("const patchStage = "), src.indexOf("const confirmCancelReason"));
        const declined = body.slice(body.indexOf("if (!window.confirm("), body.indexOf("confirm_leave_final: true"));
        const iDecline = declined.indexOf("callbacks.onDecline?.()");
        const iFinish = declined.indexOf("callbacks.onFinish?.()");
        const iReturn = declined.indexOf("return;");
        assert.ok(iFinish > -1 && iReturn > iFinish, "onFinish tem de correr antes do return");
        assert.ok(iDecline > -1 && iReturn > iDecline, "onDecline tem de correr antes do return");

        const confirm = src.slice(src.indexOf("const confirmCancelReason"), src.indexOf("const handleDrop"));
        assert.match(confirm, /onDecline: closeCancelModal/);
        assert.match(confirm, /onFinish: \(\) => setCancelSaving\(false\)/);
        assert.match(confirm, /resend_client_email: true/);
    });

    test(`${name}.jsx: o modal do motivo oferece «Enviar de novo o email ao cliente»`, () => {
        const src = ler(file);
        const modal = src.slice(src.indexOf("<CancelReasonModal"));
        assert.match(modal, /resendClientEmail=\{cancelResend\}/);
        assert.match(modal, /onResendClientEmailChange=\{setCancelResend\}/);
        assert.match(modal, /onClose=\{closeCancelModal\}/);
    });
}

test("CancelReasonModal: a caixa existe, desligada por omissão", () => {
    const src = ler("resources/js/Components/ProcessManagement/CancelReasonModal.jsx");
    assert.match(src, /resendClientEmail = false/);
    assert.ok(src.includes("Enviar de novo o email ao cliente"));
});

test("Detail.jsx: recusar fecha o modal e repõe a etapa; o reenvio do RGPD mantém a flag", () => {
    const src = ler("resources/js/Pages/ProcessManagement/Detail.jsx");
    const start = src.indexOf("const submitStageUpdate = ");
    const body = src.slice(start, src.indexOf("const handleSave = async", start));
    const declined = body.slice(body.indexOf("if (!window.confirm(leaveFinalStageMessage"), body.indexOf("confirm_leave_final: true"));
    assert.match(declined, /setCurrentStage\(proposal\.stage\)/);
    assert.match(declined, /setCancelReasonModalOpen\(false\)/);
    assert.match(declined, /return;/);
    // A segunda tentativa (RGPD) leva o pedido inteiro — senão perguntava duas vezes.
    assert.match(body, /submitStageUpdate\(\{ \.\.\.extraPayload, confirm_resend_rgpd: true \}\)/);
    assert.match(body, /resend_client_email: true/);
});
