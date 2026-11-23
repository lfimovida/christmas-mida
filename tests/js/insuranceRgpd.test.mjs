import test from 'node:test';
import assert from 'node:assert/strict';
import { REASON_ERROR, consentBadge, changedPersonFields, reasonIsValid, rgpdWillSend, rgpdRequestCount, isHolderLine, emissionCcReadLine, insuranceProposalLabel, rejectedAlert, displayDate, displayDateTime } from '../../resources/js/lib/insuranceRgpd.js';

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

// validação #1451 (B): «ok» não chega e a mensagem diz porquê
test('reasonIsValid: menos de 3 caracteres não chega, e a mensagem di-lo', () => {
    assert.equal(reasonIsValid('ok'), false);
    assert.equal(reasonIsValid(' ok '), false);
    assert.equal(reasonIsValid('sim'), true);
    assert.equal(REASON_ERROR, 'Indique o motivo da correção (pelo menos 3 caracteres).');
});

// validação #1451 (4): o Coordenador não recebe datas — nunca «em null»
test('consentBadge: sem data, sem «em …»', () => {
    assert.equal(consentBadge({ state: 'signed', signed_at: null }).label, 'Assinado');
    assert.equal(consentBadge({ state: 'sent', sent_at: null }).label, 'Enviado');
    assert.equal(consentBadge({ state: 'rejected', rejected_at: null }).label, 'Recusado RGPD');
    assert.equal(consentBadge({ state: 'withdrawn' }).label, 'Retirado RGPD');
    assert.equal(consentBadge({ state: 'signed', signed_at: '19/11/2026, 11:54' }).label, 'Assinado em 19/11/2026, 11:54');
});

// validação #1451 (2): email inválido
test('consentBadge: email inválido tem o seu próprio estado', () => {
    assert.deepEqual(consentBadge({ state: 'email_invalid' }), { tone: 'no', label: 'Email inválido — o pedido não saiu' });
});

test('assistente: o pedido sai sempre, menos a quem não tem email válido (LF-1773)', () => {
    const people = [
        { index: 0, email_valid: true, role: 'Tomador' },
        { index: 1, email_valid: false, role: '1.ª pessoa segura' },
        { index: 2, email_valid: true, role: '2.ª pessoa segura' },
    ];
    assert.equal(rgpdWillSend(people[0]), true);
    assert.equal(rgpdWillSend(people[1]), false);
    assert.equal(rgpdRequestCount(people), 2);
    // validação #1451 (7): em modo de treino nada sai
    assert.equal(rgpdRequestCount(people, true), 0);
});

test('assistente: a linha do tomador (também «Tomador e 1.ª pessoa segura»)', () => {
    assert.equal(isHolderLine({ role: 'Tomador' }), true);
    assert.equal(isHolderLine({ role: 'Tomador e 1.ª pessoa segura' }), true);
    assert.equal(isHolderLine({ role: '2.ª pessoa segura' }), false);
});

// validação #1451 (10b, 11)
test('textos: sem «seguro Seguro», alerta no plural, datas dd/mm/aaaa', () => {
    assert.equal(insuranceProposalLabel('Seguro de Saúde'), 'proposta de Seguro de Saúde');
    assert.equal(insuranceProposalLabel('Vida Pleno'), 'proposta de seguro Vida Pleno');
    assert.equal(insuranceProposalLabel(null), 'proposta de seguro');
    assert.equal(rejectedAlert(1), 'Uma pessoa recusou ou retirou o consentimento RGPD.');
    assert.equal(rejectedAlert(2), '2 pessoas recusaram ou retiraram o consentimento RGPD.');
    assert.equal(displayDate('1985-03-15'), '15/03/1985');
    assert.equal(displayDate('1985-03-15 00:00:00'), '15/03/1985');
    assert.equal(displayDate(null), '');
});

// validação #1451 (C1): a página pública mostra as datas como o detalhe, sem segundos
test('displayDateTime: dd/mm/aaaa, HH:mm na hora de Lisboa', () => {
    assert.equal(displayDateTime('2026-11-19T11:54:33+00:00'), '19/11/2026, 11:54');
    assert.equal(displayDateTime('2026-07-01T23:30:05+00:00'), '02/07/2026, 00:30');
    assert.equal(displayDateTime(null), '');
    assert.equal(displayDateTime('não é data'), 'não é data');
});

test('cartão: a leitura do CC na emissão (LF-1773)', () => {
    assert.equal(emissionCcReadLine({ date: '19/11/2026', consultant: 'Rui Consultor' }), 'CC lido na emissão a 19/11/2026 · declarado por Rui Consultor');
    // Coordinator (anonymised): neither date nor name.
    assert.equal(emissionCcReadLine({ date: null, consultant: null }), 'CC lido na emissão');
    assert.equal(emissionCcReadLine(null), null);
});
