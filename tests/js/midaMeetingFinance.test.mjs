import assert from 'node:assert/strict';
import { test } from 'node:test';
import { costLabel, costRows } from '../../resources/js/lib/midaMeetingFinance.js';

test('financial presentation keeps decimals, separates currencies and never makes unknown free', () => {
    const rows = costRows({
        lines: [
            { measurement: { service: 'tts', model: 'synthetic' }, amount: '0.001', currency: 'ABC', cost_status: 'estimated' },
            { measurement: { service: 'recall' }, amount: '10.00', currency: 'USD', cost_status: 'reconciled' },
        ],
        unknown: [{ measurement: { service: 'stt' }, reason: 'missing_tariff' }],
    });
    assert.equal(rows[0].value, '0.001 ABC (Custo estimado)');
    assert.equal(rows[1].value, '10.00 USD (Custo reconciliado)');
    assert.equal(rows[2].value, 'Desconhecido');
    assert.equal(costLabel('partial'), 'Estimativa parcial');
    assert.equal(costLabel('unknown'), 'Custo desconhecido');
    assert.deepEqual(costRows({}), []);
});
