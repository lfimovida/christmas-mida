import assert from 'node:assert/strict';
import { test } from 'node:test';
import { costLabel, costRows, reconciliationRows, limitRows } from '../../resources/js/lib/midaMeetingFinance.js';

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

test('reconciliation preserves currencies and unknown values', () => {
    const rows = reconciliationRows({ reconciliation: { rows: [
        { provider: 'fixture', service: 'recall', currency: 'USD', from: '2026-10-01', until: '2026-11-01', estimated: '10.00', invoiced: null, difference: null, unallocated: '2.00', status: 'partial', reasons: ['missing_usage'] },
    ] } });
    assert.equal(rows[0].estimated, '10.00');
    assert.equal(rows[0].invoiced, 'Desconhecido');
    assert.equal(rows[0].unallocated, '2.00');
    assert.equal(rows[0].incomplete, true);
});

test('limits stay read-only and indeterminate values are not zero', () => {
    const rows = limitRows({ reconciliation: { limits: [{ currency: 'EUR', basis: 'estimated', threshold: '100', amount: null, status: 'indeterminate', delivery: 'disabled' }] } });
    assert.equal(rows[0].value, 'Desconhecido');
    assert.equal(rows[0].status, 'Indeterminado');
});

test('financial panel renders reconciliation totals, credits and disabled alert history', async () => {
    const { loadPage, renderPage, plain } = await import('./renderPage.mjs');
    const Page = await loadPage('Mida/Financeiro/Index.jsx');
    const text = plain(renderPage(Page, { auth: { user: { id: 1, name: 'Reader', roles: ['CEO'] } }, finance: {
        from: '2026-10-01', until: '2026-11-01', lines: [], totals: {}, reconciliation: {
            synthetic: true, status: 'difference', persisted: false,
            rows: [
                { provider: 'fixture', service: 'recall', currency: 'EUR', from: '2026-10-01', until: '2026-11-01', estimated: '0.00', invoiced: null, difference: null, unallocated: '0.00', status: 'partial', reasons: ['tax', 'period_mismatch'] },
                { provider: 'fixture', service: 'tts', currency: 'USD', from: '2026-10-01', until: '2026-11-01', estimated: null, invoiced: '0', difference: '0', unallocated: null, status: 'matched', reasons: ['ambiguous_usage_currency'] },
            ],
            totals: { EUR: { estimated: '0.00', invoiced: null, difference: null, unallocated: '0.00' }, USD: { estimated: null, invoiced: '0', difference: '0', unallocated: null } },
            limits: [{ currency: 'EUR', basis: 'estimated', threshold: '100', amount: null, status: 'indeterminate', delivery: 'disabled' }],
            credits: [{ provider: 'fixture', service: 'recall', unit: 'second', granted: '0', balance: null, balance_status: 'unavailable', eligible: '0', remaining: null, observed: '0', billable: '0', estimated: '0', pay_as_you_go: null, from: '2026-10-01', until: '2026-10-31', conditions: 'synthetic' }],
            alerts: { delivery: 'disabled', count: 2 },
        },
    } }));
    assert.match(text, /Estado: Com diferenças/);
    assert.match(text, /EUR estimado: 0.00/);
    assert.match(text, /USD estimado: Desconhecido/);
    assert.match(text, /Fatura em falta|Faturado: Desconhecido/);
    assert.match(text, /Valor agregado de outro período/);
    assert.match(text, /pay-as-you-go desconhecido second/);
    assert.match(text, /Entrega desativada; histórico de alertas: 2/);
    assert.doesNotMatch(text, /Enviar|email real|Ativar/);
});

test('financial panel states provider balance unavailable without credits', async () => {
    const { loadPage, renderPage, plain } = await import('./renderPage.mjs');
    const Page = await loadPage('Mida/Financeiro/Index.jsx');
    const text = plain(renderPage(Page, { auth: { user: { id: 1, name: 'Reader', roles: ['SuperAdmin'] } }, finance: { from: '2026-10-01', until: '2026-11-01', reconciliation: { synthetic: true, status: 'unknown', persisted: true, rows: [], totals: {}, limits: [], credits: [], alerts: { delivery: 'disabled', count: 0 } } } }));
    assert.match(text, /Saldo do fornecedor indisponível/);
});

test('provider durations preserve zero and unknown separately from billed usage', () => {
    const rows = reconciliationRows({ reconciliation: { rows: [{ usage_reports: [
        { scope: 'bot_session', unit: 'second', observed: '0', estimated: '20', billable: null, billed: '10', complete: false },
    ] }] } });
    assert.equal(rows[0].usage[0].observed, '0');
    assert.equal(rows[0].usage[0].billable, 'Desconhecido');
    assert.equal(rows[0].usage[0].billed, '10');
});

test('financial history shows calculation differences and held alert attempts without write controls', async () => {
    const { loadPage, renderPage, plain } = await import('./renderPage.mjs');
    const Page = await loadPage('Mida/Financeiro/Index.jsx');
    const text = plain(renderPage(Page, { auth: { user: { id: 1, name: 'Reader', roles: ['SuperAdmin'] } }, finance: {
        from: '2026-10-01', until: '2026-11-01', totals: {}, history: { limit: 20,
            calculations: [{ calculated_at: '2026-10-14', status: 'difference', totals: { EUR: { estimated: '0', invoiced: '5', difference: '5' } } }],
            alerts: [{ created_at: '2026-10-14', status: 'reached', basis: 'invoiced', currency: 'EUR', amount: '5', threshold: '5', attempts: 1 }],
        },
    } }));
    assert.match(text, /Histórico financeiro sintético/);
    assert.match(text, /EUR: estimado 0, faturado 5, diferença 5/);
    assert.match(text, /Limite atingido/);
    assert.match(text, /Entrega desativada; preparações registadas: 1/);
    assert.doesNotMatch(text, /Enviar|Alterar tarifas|Ativar/);
});
