// LF-1596 — a FINE traz um montante diferente do do processo: a gestora é avisada
// ao aplicar e na coluna do mapa (nada é bloqueado nem reescrito).
//
//   node --test tests/js/fineLoanAmountWarning.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { loadModule } from './renderPage.mjs';

const { fineLoanAmountMismatch, fineColumnAmountWarning } = await loadModule('lib/fineReview.js');
const NB = ' ';

test('6-digit amounts: warns with the grouped pt-PT message', () => {
    const w = fineLoanAmountMismatch('200000,00€', '120000,00€');
    assert.equal(w.message, `O montante da FINE (200${NB}000${NB}€) difere do montante do processo (120${NB}000${NB}€). Confirme qual está correto.`);
});

test('4-digit amounts are not grouped', () => {
    const w = fineLoanAmountMismatch('1500,00€', '1200,00€');
    assert.equal(w.message, `O montante da FINE (1500${NB}€) difere do montante do processo (1200${NB}€). Confirme qual está correto.`);
});

test('equal amounts (any formatting), or a missing side, raise nothing', () => {
    assert.equal(fineLoanAmountMismatch('120000,00€', '120.000,00 €'), null);
    assert.equal(fineLoanAmountMismatch('120000,00€', ''), null);
    assert.equal(fineLoanAmountMismatch('', '120000,00€'), null);
});

test('the map column warns only when a FINE filled it and the amount differs', () => {
    const sc = { expenses: { valorEmprestimo: ['200000,00€', '200000,00€', '120000,00€'], sourceBankFineId: ['7', '', '9'] } };
    assert.match(fineColumnAmountWarning(sc, 0, '120000,00€'), /200.000.€.*120.000.€/);
    assert.equal(fineColumnAmountWarning(sc, 1, '120000,00€'), null, 'hand-typed column: nothing to compare');
    assert.equal(fineColumnAmountWarning(sc, 2, '120000,00€'), null, 'equal amount');
});

test('Detail wires the toast and the column caption', () => {
    const detail = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(detail, /fineLoanAmountMismatch\(amountField\.proposed, defaultLoanCapital\)/);
    assert.equal((detail.match(/data-testid="fine-amount-warning"/g) || []).length, 2);
});
