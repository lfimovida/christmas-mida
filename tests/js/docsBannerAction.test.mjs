// LF-1461 — a faixa «Documentos» do 1.º titular oferecia «Reenviar Pedido»
// mesmo depois de o cliente ter submetido com documentos em falta; o servidor
// recusa esse reenvio («a documentação já foi submetida»). Com a submissão feita
// e documentos em falta o botão certo é «Lembrar cliente».
//
//   node --test tests/js/docsBannerAction.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';

import { docsBannerAction } from '../../resources/js/lib/processHolderIntegrity.js';

test('submetido com 1 em falta e gestão de crédito → Lembrar cliente (nunca Reenviar)', () => {
    assert.equal(docsBannerAction({ docsSubmitted: true, docsMissing: 1, canRemind: true }), 'remind');
});

test('submetido com documentos em falta mas sem direito ao lembrete → nenhum botão que o servidor recusa', () => {
    assert.equal(docsBannerAction({ docsSubmitted: true, docsMissing: 3, canRemind: false }), null);
});

test('ainda não submetido → Reenviar Pedido, como antes (com ou sem direito ao lembrete)', () => {
    assert.equal(docsBannerAction({ docsSubmitted: false, docsMissing: 5, canRemind: false }), 'resend');
    assert.equal(docsBannerAction({ docsSubmitted: false, docsMissing: 5, canRemind: true }), 'resend');
});

test('submetido e completo → nada a lembrar', () => {
    assert.equal(docsBannerAction({ docsSubmitted: true, docsMissing: 0, canRemind: true }), null);
});

test('documentação devolvida → nenhum dos dois (tem o seu próprio reenvio)', () => {
    assert.equal(docsBannerAction({ docsSubmitted: false, docsMissing: 2, docsReturned: true, canRemind: true }), null);
});

// Ligação no Detail.jsx: o helper só protege se a página o usar mesmo.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const read = (rel) => readFileSync(fileURLToPath(new URL(rel, import.meta.url)), 'utf8');
const detailSrc = read('../../resources/js/Pages/ProcessManagement/Detail.jsx');
const panelSrc = read('../../resources/js/Components/ProcessManagement/ClientSubmittedDocsCard.jsx');

test('Detail.jsx: «Reenviar Pedido» e «Lembrar cliente» passam ambos por docsBannerAction', () => {
    const resend = detailSrc.indexOf("'Reenviar Pedido'");
    const remind = detailSrc.indexOf('Lembrar cliente (${docsMissing} em falta)');
    assert.ok(resend > 0 && remind > 0, 'os dois botões existem');
    const resendGate = detailSrc.lastIndexOf('docsBannerAction({', resend);
    assert.ok(resendGate > 0 && resend - resendGate < 1500, 'Reenviar Pedido tem de estar guardado por docsBannerAction');
    assert.match(detailSrc.slice(resendGate, resendGate + 250), /\)\s*===\s*'resend'/);
    const remindGate = detailSrc.lastIndexOf('docsBannerAction({', remind);
    assert.ok(remindGate > 0 && remind - remindGate < 1500, 'Lembrar cliente tem de estar guardado por docsBannerAction');
    assert.match(detailSrc.slice(remindGate, remindGate + 250), /\)\s*===\s*'remind'/);
});

test('Detail.jsx: o botão da faixa abre o diálogo de confirmação do painel (não envia ao primeiro clique)', () => {
    assert.match(detailSrc, /onDocsReminder=\{\(\) => setDocsReminderOpen\(true\)\}/);
    assert.match(detailSrc, /reminderOpen=\{docsReminderOpen\}/);
    assert.doesNotMatch(detailSrc, /onDocsReminder=\{handleSendDocsReminder\}/);
    assert.match(panelSrc, /reminderOpenProp \?\? reminderOpenLocal/);
});

test('Detail.jsx: a permissão do lembrete vem do servidor e N da lista de todos os titulares', () => {
    assert.match(detailSrc, /canRemindDocs=\{!!docsRequest\.can_remind\}/);
    assert.match(detailSrc, /docsRemindCount=\{\(docsRequest\.missing_documents \|\| \[\]\)\.length\}/);
    assert.match(detailSrc, /canRemind=\{!!docsRequest\.can_remind\}/);
});
