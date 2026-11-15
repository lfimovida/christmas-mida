// LF-1393 — os textos da secção «Comissões e salário» da ficha: o estado do
// mês, a mudança agendada e cada linha do histórico (o quê, antes → depois,
// desde quando, quem e quando).
//
// Correr: `node tests/js/payFlags.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { PAY_FLAGS, payFlagLabel, monthLabel, payFlagStatus, payFlagHistoryLine } from '../../resources/js/lib/payFlags.js';

test('the two flags, in the order the page shows them', () => {
    assert.deepStrictEqual(PAY_FLAGS, ['receives_commissions', 'receives_salary']);
    assert.strictEqual(payFlagLabel('receives_commissions'), 'Recebe comissões');
    assert.strictEqual(payFlagLabel('receives_salary'), 'Recebe salário');
});

test('month labels', () => {
    assert.strictEqual(monthLabel('2026-12'), 'dezembro de 2026');
    assert.strictEqual(monthLabel('2027-01'), 'janeiro de 2027');
    assert.strictEqual(monthLabel('2026-13'), '2026-13');
    assert.strictEqual(monthLabel(null), '');
});

test('status shows the current value and a scheduled change', () => {
    assert.strictEqual(payFlagStatus({ current: true, scheduled: null }), 'ligado');
    assert.strictEqual(
        payFlagStatus({ current: true, scheduled: { value: false, from: '2026-12' } }),
        'ligado (passa a desligado em dezembro de 2026)',
    );
});

test('a history line says what, before → after, from when, who and when', () => {
    const line = payFlagHistoryLine({
        flag: 'receives_salary', old_value: false, new_value: true, from: '2026-11',
        changed_by: 'Ana Financeira', created_at: '2026-11-15 10:00',
    });
    assert.strictEqual(line, 'Recebe salário: desligado → ligado a partir de novembro de 2026 — Ana Financeira, 2026-11-15 10:00');
    assert.match(payFlagHistoryLine({ flag: 'receives_commissions', old_value: true, new_value: false, from: '2026-12', changed_by: null, created_at: 'x' }),
        /entretanto removido/);
});
