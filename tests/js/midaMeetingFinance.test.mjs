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

test('aggregated usage keeps exact quantities and shows zero consumption explicitly', () => {
    const rows = costRows({ lines: [
        { measurement: { provider: 'fixture', service: 'tts', unit: 'character' }, quantity: '600.000000000000', amount: '6.00', currency: 'EUR', cost_status: 'estimated' },
        { measurement: { quantity: '0', unit: 'second' }, amount: '0.00', currency: 'EUR', cost_status: 'estimated' },
    ] });
    assert.equal(rows[0].label, 'fixture · tts · character');
    assert.match(rows[0].value, /Consumo: 600\.000000000000 character/);
    assert.match(rows[1].value, /Consumo: 0 second/);
});

test('financial page renders aggregates and incomplete costs without meeting controls', async () => {
    const { loadPage, renderPage, plain } = await import('./renderPage.mjs');
    const Page = await loadPage('Mida/Financeiro/Index.jsx');
    const html = renderPage(Page, {
        auth: { user: { id: 1, name: 'Synthetic reader', roles: ['SuperAdmin'] } },
        finance: {
            from: '2026-10-01', until: '2026-11-01', incomplete: true, cost_status: 'partial',
            lines: [{ measurement: { provider: 'fixture', service: 'tts', unit: 'character' }, quantity: '600', amount: '6.00', currency: 'EUR', cost_status: 'estimated' }],
            unknown: [{ reason: 'missing_quote', count: 1 }], totals: { EUR: '6.00' },
        },
    });
    const text = plain(html);
    assert.match(text, /pendente de validação pelo André/);
    assert.match(text, /Estimativa parcial/);
    assert.match(text, /Consumo: 600 character/);
    assert.match(text, /Subtotal conhecido \(EUR\)/);
    assert.match(text, /Desconhecido/);
    assert.doesNotMatch(text, /Enviar a Mida|Silenciar|Descarregar|Importar faturas|Alterar tarifas/);
    assert.match(html, /type="month"/);
});
