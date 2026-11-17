// LF-100467 — o compositor de notas mostra a quem do casal segue a cópia ao
// cliente (WhatsApp/email) e envia `holder_id`; a lista de notas mostra o
// destinatário. Teste de fonte, como os restantes do Detail.jsx.
//
//   node --test tests/js/noteWhatsappRecipient.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
const composer = src.slice(src.indexOf('function ProcessNotesCard('), src.indexOf('// ---- Simulation Map helpers'));

test('o seletor só aparece quando a nota segue ao cliente por WhatsApp ou email', () => {
    assert.match(composer, /const showRecipient = assign\.cliente && \(channels\.email \|\| channels\.whatsapp \|\| \(whatsappDisabled && holderId !== defaultRecipientId\)\) && recipients\.length > 0/);
    assert.match(composer, /\{showRecipient && \(/);
    assert.match(composer, /data-testid="note-recipient"/);
});

test('o pedido leva holder_id só quando o seletor está visível', () => {
    assert.match(composer, /\.\.\.\(showRecipient && holderId \? \{ holder_id: Number\(holderId\) \} : \{\}\)/);
});

test('o predefinido é o do servidor (1.º titular) e o formulário volta a ele', () => {
    assert.match(composer, /whatsappMeta\?\.default_recipient_id/);
    assert.match(composer, /setHolderId\(defaultRecipientId\);\s*\n\s*clearAttachment\(\);/);
});

test('o telefone e o email do titular escolhido ficam visíveis', () => {
    assert.match(composer, /WhatsApp: \{selectedRecipient\.phone/);
    assert.match(composer, /Email: \{selectedRecipient\.email/);
});

test('a via WhatsApp segue o estado de resposta do titular escolhido', () => {
    assert.match(composer, /replyMeta\?\.reply_state !== 'ok'/);
    assert.doesNotMatch(composer, /whatsappMeta\?\.reply_state !== 'ok'/);
});

test('a lista de notas mostra o destinatário', () => {
    assert.match(composer, /note\.recipient_label \? ` \(\$\{note\.recipient_label\}\)` : ''/);
});

test('o seletor não desaparece com um titular sem consentimento escolhido (estado preso)', () => {
    // O WhatsApp desmarca-se sozinho para o titular escolhido; o seletor tem de
    // continuar visível enquanto o titular não predefinido está escolhido.
    assert.match(composer, /whatsappDisabled && holderId !== defaultRecipientId/);
    // E o motivo aparece junto do seletor, com o titular nomeado.
    assert.match(composer, /data-testid="note-recipient-hint"/);
    // LF-1494: the hint also takes the process's holder nouns («sócio-gerente»).
    assert.match(composer, /WhatsApp indisponível para o \{selectedRecipient\.label\}: \{whatsappReplyHint\(selectedRecipient(, holderNouns)?\)\}/);
});
