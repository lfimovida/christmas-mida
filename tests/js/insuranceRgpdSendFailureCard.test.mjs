// LF-101093 — the staff card «Consentimento RGPD» of an insurance proposal when
// the request to a person did not go out (Ricardo, 23/11/2026):
//   - the send FAILED (relay refused it, template broke): a red «Não enviado —
//     o envio falhou» badge, the reason under it («Motivo: …») and «Reenviar
//     pedido» — never «Por enviar»;
//   - the email type is SWITCHED OFF: a neutral «Não enviado — tipo desligado»
//     badge, no red, no reason line, «Reenviar pedido» still there;
//   - the coordinator (anonymised) gets the state without the reason.
//
//   node --test tests/js/insuranceRgpdSendFailureCard.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { loadComponent, renderPage, plain } from './renderPage.mjs';
import { consentBadge } from '../../resources/js/lib/insuranceRgpd.js';

const Card = await loadComponent('Components/Proposals/Review/InsurancePeopleRgpd.jsx');

const RELAY = 'Expected response code "250" but got code "550", with message "550 5.1.1 Recipient address rejected: User unknown".';

const person = (extra = {}) => ({
    type: 'insured_person',
    id: 7,
    role: '1.ª pessoa segura',
    name: 'Diana Primeira',
    email: 'diana@example.invalid',
    state: 'pending',
    send_failure: null,
    sent_at: null,
    signed_at: null,
    rejected_at: null,
    birth_date: null,
    can_resend: true,
    can_edit: false,
    can_read_cc: false,
    ...extra,
});
const card = (people) => renderPage(Card, { proposalId: 1, data: { consent_enabled: true, edit_enabled: false, any_rejected: false, erasure: null, erased_on: null, people } });

test('consentBadge: a failed send is a red «não enviado», never «Por enviar»', () => {
    assert.deepEqual(consentBadge({ state: 'send_failed' }), { tone: 'no', label: 'Não enviado — o envio falhou' });
    assert.deepEqual(consentBadge({ state: 'type_off' }), { tone: 'pending', label: 'Não enviado — tipo de email desligado' });
});

test('the card: failed → red badge, the reason and «Reenviar pedido»', () => {
    const html = card([person({ state: 'send_failed', send_failure: RELAY })]);
    const text = plain(html);
    assert.match(text, /Consentimento RGPD: Não enviado — o envio falhou/);
    assert.ok(!text.includes('Por enviar'), text);
    assert.match(text, /Motivo: Expected response code "250" but got code "550", with message "550 5\.1\.1 Recipient address rejected: User unknown"\./);
    assert.match(text, /Reenviar pedido/);
    assert.match(html, /bg-red-100 text-red-900[^>]*>Não enviado — o envio falhou/);
    assert.match(html, /data-testid="insurance-rgpd-send-failure"/);
});

test('the card: type switched off → neutral badge, no reason line, still «Reenviar pedido»', () => {
    const html = card([person({ state: 'type_off' })]);
    const text = plain(html);
    assert.match(text, /Consentimento RGPD: Não enviado — tipo de email desligado/);
    assert.ok(!html.includes('insurance-rgpd-send-failure'), 'no «Motivo» for a type switched off');
    assert.ok(!/bg-red-100 text-red-900[^>]*>Não enviado/.test(html), 'a type switched off is not red');
    assert.match(text, /Reenviar pedido/);
});

test('the card: the coordinator sees the failed state without the reason', () => {
    const text = plain(card([person({ state: 'send_failed', send_failure: null, name: null, email: null, can_resend: false })]));
    assert.match(text, /Não enviado — o envio falhou/);
    assert.ok(!text.includes('Motivo'), text);
    assert.ok(!text.includes('Reenviar pedido'), text);
});
