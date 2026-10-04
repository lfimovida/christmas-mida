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
