import test from 'node:test';
import assert from 'node:assert/strict';
import { consentBadge, changedPersonFields, reasonIsValid } from '../../resources/js/lib/insuranceRgpd.js';

test('consentBadge: um estado por pessoa, com a data certa', () => {
    assert.deepEqual(consentBadge({ state: 'signed', signed_at: '17-11-2026 11:05' }), { tone: 'ok', label: 'Assinado em 17-11-2026 11:05' });
    assert.deepEqual(consentBadge({ state: 'sent', sent_at: '17-11-2026 10:42' }), { tone: 'sent', label: 'Enviado em 17-11-2026 10:42' });
    assert.equal(consentBadge({ state: 'rejected', rejected_at: '17-11-2026 11:20' }).tone, 'no');
    assert.match(consentBadge({ state: 'rejected', rejected_at: '17-11-2026 11:20' }).label, /^Recusado RGPD em /);
    assert.match(consentBadge({ state: 'withdrawn', rejected_at: 'x' }).label, /^Retirado RGPD em /);
    assert.equal(consentBadge({ state: 'none' }).label, 'Por enviar');
    assert.equal(consentBadge(undefined).tone, 'pending');
});

test('changedPersonFields: só o que mudou, sem espaços a mais', () => {
    const person = { name: 'Marta Exemplo', birth_date: '1986-05-03' };
    assert.deepEqual(changedPersonFields(person, { name: 'Marta Exemplo', birth_date: '1986-05-03' }), {});
    assert.deepEqual(changedPersonFields(person, { name: '  Marta   Exemplo Silva ', birth_date: '1986-05-03' }), { name: 'Marta Exemplo Silva' });
    assert.deepEqual(changedPersonFields(person, { name: 'Marta Exemplo', birth_date: '1986-05-04' }), { birth_date: '1986-05-04' });
    assert.deepEqual(changedPersonFields(person, { name: '', birth_date: '' }), {});
});

test('reasonIsValid: o motivo é obrigatório', () => {
    assert.equal(reasonIsValid(''), false);
    assert.equal(reasonIsValid('  a '), false);
    assert.equal(reasonIsValid('erro de digitação'), true);
});
