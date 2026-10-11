// LF-1143 — a página pública de escolha do banco mostra UM banco de cada vez
// num telemóvel (`compact`), com «Ver FINE» e «Escolher» em botões grandes, e a
// grelha de sempre fora dele. Mais: o mapa interno tem a 1.ª coluna e a linha
// dos bancos fixas dentro do próprio scroll.
//
// Correr: `node tests/js/bankChoiceCompact.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { loadPage, renderPage } from './renderPage.mjs';

const BankChoice = await loadPage('Public/BankChoice.jsx');
const bank = (name) => ({ bank_name: name, prestacao: '350,00€', duracao: '30', seguro_vida: '40,00€', multirriscos: '20,00€' });
const props = (extra = {}) => ({
    token: 'tok', processNumber: 'LFS.01.001',
    scenarios: [{
        index: 0, name: null, type: 'fixa', loan_amount: '150000,00€',
        banks: [bank('CGD'), bank('BPI'), bank('SANTANDER')],
        finesByBank: { BPI: 42, SANTANDER: 43 },
    }],
    defaultScenarioIndex: 0, defaultView: 'mensal', ...extra,
});

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

test('compact: um cartão, separadores por banco, sem FINE no banco ativo', () => {
    const html = renderPage(BankChoice, props({ compact: true }));
    assert.match(html, /data-testid="bank-choice-compact"/);
    assert.ok(!/<table/.test(html), 'sem a grelha');
    assert.equal((html.match(/role="tab"/g) || []).length, 3);
    assert.ok(!/Ver FINE/.test(html));
    assert.match(html, /Sem FINE/);
});

test('compact: um banco com FINE mostra os dois botões', () => {
    const html = renderPage(BankChoice, props({
        compact: true,
        scenarios: [{ index: 0, name: null, type: 'fixa', loan_amount: '150000,00€', banks: [bank('BPI'), bank('CGD')], finesByBank: { BPI: 42 } }],
    }));
    assert.equal((html.match(/Ver FINE/g) || []).length, 1);
    assert.match(html, /Escolher/);
    assert.match(html, /min-h-\[44px\]/);
});

test('sem compact (SSR / ecrã largo): a grelha de sempre', () => {
    const html = renderPage(BankChoice, props());
    assert.match(html, /<table/);
    assert.ok(!/bank-choice-compact/.test(html));
});

test('mapa interno: contentor com scroll próprio e 1.ª coluna + cabeçalho fixos', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(src, /data-testid="sim-map-scroll"/);
    assert.match(src, /overflow-auto max-h-\[75vh\]/);
    assert.match(src, /\[&>\.grid>\*:first-child\]:sticky/);
    assert.match(src, /sticky top-0 z-20 bg-white/);
});

console.log(`${passed} passed`);
