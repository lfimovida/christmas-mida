// LF-1647: o rótulo e o texto dos avisos RGPD seguem o motivo, não o tipo.
// Run: `node tests/js/rgpdConsentLabels.test.mjs`.
import assert from 'node:assert';
import { rgpdConsentTitle, rgpdConsentMessage, rgpdRejectionHeadline } from '../../resources/js/lib/rgpdConsentLabels.js';
import { readFileSync } from 'node:fs';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

test('withdrawal reads «Retirado» on both types', () => {
    for (const type of ['rgpd_consent_expired', 'rgpd_consent_rejected']) {
        for (const reason of ['client_withdrew_post_acceptance', 'client_withdrew_partial']) {
            assert.strictEqual(rgpdConsentTitle(type, reason), 'Consentimento RGPD Retirado');
            assert.match(rgpdConsentMessage(type, { reason, proposal_number: '5082' }), /retirou/);
        }
    }
});
test('an explicit refusal under the expired type reads «Recusado»', () => {
    assert.strictEqual(rgpdConsentTitle('rgpd_consent_expired', 'client_explicit'), 'Consentimento RGPD Recusado');
    assert.strictEqual(rgpdConsentTitle('rgpd_consent_expired', 'late_addition_explicit'), 'Consentimento RGPD Recusado');
});
test('plain expiry and plain rejection keep the type label', () => {
    assert.strictEqual(rgpdConsentTitle('rgpd_consent_expired', undefined), null);
    assert.strictEqual(rgpdConsentTitle('rgpd_consent_rejected', 'client_explicit'), null);
    assert.strictEqual(rgpdConsentTitle('other', 'client_withdrew_partial'), null);
});
test('the partial branch no longer falls to «não recebido a tempo»', () => {
    const m = rgpdConsentMessage('rgpd_consent_expired', { reason: 'client_withdrew_partial', proposal_id: 9 });
    assert.doesNotMatch(m, /a tempo/);
    assert.match(m, /#9/);
    assert.match(rgpdConsentMessage('rgpd_consent_expired', {}), /não recebido a tempo/);
    assert.match(rgpdConsentMessage('rgpd_consent_rejected', { reason: 'client_explicit' }), /recusou/);
});
// LF-1731 — o título do aviso no detalhe do processo.
test('process headline says «retirado» after a withdrawal', () => {
    assert.match(rgpdRejectionHeadline('withdrawn_post_acceptance'), /retirado/);
    assert.doesNotMatch(rgpdRejectionHeadline('withdrawn_post_acceptance'), /recusad|não aceite/);
});
test('refusal, expiry and legacy rows keep «Proposta recusada — RGPD não aceite»', () => {
    for (const kind of ['rejected_pre_acceptance', 'expired_timeout', undefined, null]) {
        assert.strictEqual(rgpdRejectionHeadline(kind), 'Proposta recusada — RGPD não aceite');
    }
});
test('Detail.jsx uses the helper, not a fixed headline', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(src, /\{rgpdRejectionHeadline\(rgpdRejectionKind\)\}/);
    assert.doesNotMatch(src, />\s*Proposta recusada — RGPD não aceite\s*</);
});
console.log(`${passed} ok`);
