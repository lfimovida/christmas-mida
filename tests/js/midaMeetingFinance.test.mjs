import assert from 'node:assert/strict';
import { test } from 'node:test';
import { costLabel, costRows, reconciliationRows, limitRows, limitState, limitAlertLabel, formatMoney, monthStatus, formatQuantity } from '../../resources/js/lib/midaMeetingFinance.js';

test('financial presentation keeps decimals, separates currencies and never makes unknown free', () => {
    const rows = costRows({
        lines: [
            { measurement: { service: 'tts', model: 'synthetic' }, amount: '0.001', currency: 'ABC', cost_status: 'estimated' },
            { measurement: { service: 'recall' }, amount: '10.00', currency: 'USD', cost_status: 'reconciled' },
        ],
        unknown: [{ measurement: { service: 'stt' }, reason: 'missing_tariff' }],
    });
    assert.equal(rows[0].value, '0,001 ABC (Custo estimado)');
    assert.equal(rows[1].value, '10,00 USD (Custo reconciliado)');
    assert.equal(rows[2].value, 'Desconhecido — Preço em falta');
    assert.equal(costLabel('partial'), 'Estimativa parcial');
    assert.equal(costLabel('unknown'), 'Custo desconhecido');
    assert.deepEqual(costRows({}), []);
});

test('aggregated usage keeps exact quantities and shows zero consumption explicitly', () => {
    const rows = costRows({ lines: [
        { measurement: { provider: 'fixture', service: 'tts', unit: 'character' }, quantity: '600.000000000000', amount: '6.00', currency: 'EUR', cost_status: 'estimated' },
        { measurement: { quantity: '0', unit: 'second' }, amount: '0.00', currency: 'EUR', cost_status: 'estimated' },
    ] });
    assert.equal(rows[0].label, 'fixture — Texto falado — caracteres');
    assert.match(rows[0].value, /Consumo: 600 caracteres/);
    assert.match(rows[1].value, /Consumo: 0 s/);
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
    assert.doesNotMatch(text, /pendente de validação pelo André/);
    assert.match(text, /Estimativa parcial/);
    assert.match(text, /Consumo: 600 caracteres/);
    assert.match(text, /Custo estimado conhecido 6,00 €/);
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
    assert.match(text, /EUR 0,00 € Desconhecido/);
    assert.match(text, /USD Desconhecido 0,00 USD/);
    assert.match(text, /Fatura em falta|Faturado: Desconhecido/);
    assert.match(text, /Valor agregado de outro período/);
    assert.match(text, /Créditos concedidos 0 s/);
    assert.match(text, /Alertas registados: 2/);
    assert.doesNotMatch(text, /Enviar|email real|Ativar/);
});

test('finance display formats money and month completeness without numeric coercion', () => {
    assert.equal(formatMoney('4.340000000000', 'EUR'), '4,34 €');
    assert.equal(formatMoney('0.001', 'ABC'), '0,001 ABC');
    assert.equal(formatMoney('1.235', 'EUR'), '1,24 €');
    assert.equal(formatMoney('9.999', 'EUR'), '10,00 €');
    assert.equal(formatMoney('-1.235', 'EUR'), '-1,24 €');
    assert.equal(formatMoney('12345678901234567890.985', 'EUR'), '12 345 678 901 234 567 890,99 €');
    assert.equal(formatMoney('14.5', 'JPY'), '15 JPY');
    assert.equal(formatMoney('Desconhecido', 'EUR'), 'Desconhecido');
    assert.equal(monthStatus({ cost_status: 'estimated', totals: { EUR: '4.34' } }), 'complete');
    assert.equal(monthStatus({ cost_status: 'partial', totals: { EUR: '4.34' } }), 'partial');
    assert.equal(monthStatus({ cost_status: 'unknown', totals: {} }), 'unknown');
    assert.equal(monthStatus({}), 'unknown');
    assert.equal(formatQuantity('3725', 'second'), '1 h 2 min 5 s');
    assert.equal(formatQuantity(null, 'second'), 'Desconhecido');
    assert.equal(formatQuantity('4.999999999999', 'hour'), '5 horas');
    assert.equal(formatQuantity('0.000001', 'hour'), '<0,001 horas');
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
    assert.equal(rows[0].usage[0].observed, '0 s');
    assert.equal(rows[0].usage[0].billable, 'Desconhecido');
    assert.equal(rows[0].usage[0].billed, '10 s');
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
    assert.match(text, /Histórico financeiro/);
    assert.match(text, /Estimativa: 0,00 € · Faturação: 5,00 € · Diferença: 5,00 €/);
    assert.match(text, /limite atingido/);
    assert.match(text, /Preparações registadas: 1. Sem envio; entrega desativada/);
    assert.doesNotMatch(text, /Enviar|Alterar tarifas|Ativar/);
});

test('compact monthly summary omits technical lines and guards its financial link', async () => {
    const { loadComponent, renderPage, plain } = await import('./renderPage.mjs');
    const Costs = await loadComponent('Components/Mida/MeetingCosts.jsx');
    const props = { compact: true, finance: { from: '2026-10-01', cost_status: 'partial', totals: { EUR: '4.340000000000' }, unknown: [{ reason: 'missing_tariff' }], lines: [{ measurement: { provider: 'azure_openai', unit: 'input_token' }, amount: '1', currency: 'EUR' }] } };
    const hidden = plain(renderPage(Costs, props));
    assert.match(hidden, /outubro de 2026/);
    assert.match(hidden, /Subtotal de custos conhecidos 4,34 €/);
    assert.match(hidden, /Estimativa parcial/);
    assert.match(hidden, /não representa o custo total/);
    assert.doesNotMatch(hidden, /azure_openai|input_token|Faturação importada|Abrir painel/);
    assert.match(plain(renderPage(Costs, { ...props, financeLink: true })), /Abrir painel financeiro detalhado/);
});

// LF-1922: the screen's monthly limit — 80% early warning, pill and bar.
test('limitState: below, 80% near, reached, exceeded and unknown without coercing to zero', () => {
    const at = (amount, status, basis = 'estimated') => limitState({ currency: 'USD', basis, threshold: '10.00', amount, status, source: 'screen' });
    assert.deepEqual([at('7.00', 'below').text, at('7.00', 'below').width], ['Abaixo do limite', '70%']);
    assert.deepEqual([at('8.00', 'near').text, at('8.00', 'near').tone], ['Perto do limite (80%)', 'warning']);
    assert.equal(at('10.00', 'reached').text, 'Limite atingido');
    assert.deepEqual([at('12.00', 'exceeded').text, at('12.00', 'exceeded').tone, at('12.00', 'exceeded').width, at('12.00', 'exceeded').percent], ['Limite ultrapassado', 'danger', '100%', 120]);
    assert.deepEqual([at(null, 'indeterminate', 'invoiced').text, at(null, 'indeterminate').percent], ['Indeterminado: sem fatura', null]);
    assert.equal(limitState(undefined).text, 'Sem limite definido');
    assert.equal(limitRows({ reconciliation: { limits: [{ currency: 'USD', basis: 'estimated', threshold: '10', amount: '8', status: 'near' }] } })[0].status, 'Perto (80%)');
    assert.deepEqual(['near', 'reached', 'exceeded'].map(limitAlertLabel), ['a 80%', 'atingido', 'ultrapassado']);
});

test('financial panel shows the limit form, role recipients, delivery off and the change history', async () => {
    const { loadPage, renderPage, plain } = await import('./renderPage.mjs');
    const Page = await loadPage('Mida/Financeiro/Index.jsx');
    const text = plain(renderPage(Page, { auth: { user: { id: 1, name: 'Reader', roles: ['CEO'] } }, finance: {
        from: '2026-11-01T00:00:00Z', until: '2026-12-01T00:00:00Z', lines: [], totals: { USD: '8.00' }, cost_status: 'estimated',
        reconciliation: { synthetic: true, status: 'unknown', persisted: false, rows: [], totals: {}, credits: [], alerts: { delivery: 'disabled', count: 0 },
            limits: [{ currency: 'USD', basis: 'estimated', threshold: '10.00', amount: '8.00', status: 'near', incomplete: false, delivery: 'disabled', source: 'screen' }] },
        limit_settings: { currency: 'USD', delivery: 'disabled', roles: ['CEO'], current: { from: '2026-11-01T00:00:00Z', threshold: '10.00', basis: 'estimated' },
            history: [{ at: '2026-11-23T10:00:00Z', from: '2026-11-01T00:00:00Z', threshold: '10.00', basis: 'estimated', by: 'Designer CEO' }] },
    } }));
    assert.match(text, /Perto do limite \(80%\)/);
    assert.match(text, /8,00 USD \/ limite 10,00 USD/);
    assert.match(text, /Limite mensal \(USD\)/);
    assert.match(text, /Todos os CEO/);
    assert.match(text, /Todos os SuperAdmin/);
    assert.match(text, /Envio de emails: desligado/);
    assert.match(text, /Limite 10,00 USD \(custo estimado\), a partir de novembro de 2026 · por Designer CEO/);
});
