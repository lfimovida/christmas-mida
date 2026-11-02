// LF-1492 — rótulos do painel de comissões (mês por extenso, estado do processo).
//
// Correr: `node --test tests/js/commissionsDashboard.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { periodLabel, processStateLabel } from '../../resources/js/lib/commissionsDashboard.js';

test('o período sai por extenso, em pt-PT', () => {
    assert.equal(periodLabel('2026-09'), 'setembro 2026');
    assert.equal(periodLabel('2026-03'), 'março 2026');
});

test('um período mal formado não rebenta', () => {
    assert.equal(periodLabel('2026-13'), '—');
    assert.equal(periodLabel(null), '—');
    assert.equal(periodLabel('setembro'), '—');
});

test('os três estados de um processo', () => {
    assert.equal(processStateLabel('paid'), 'Pago');
    assert.equal(processStateLabel('partial'), 'Pago em parte');
    assert.equal(processStateLabel('unpaid'), 'Por pagar');
    assert.equal(processStateLabel('x'), '—');
});
