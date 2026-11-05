// LF-1596 — a FINE traz um montante diferente do do processo: a gestora é avisada
// ao aplicar e na coluna do mapa (nada é bloqueado nem reescrito).
//
//   node --test tests/js/fineLoanAmountWarning.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { loadModule } from './renderPage.mjs';

const { fineLoanAmountMismatch, fineColumnAmountWarning, fineProcessLoanAmount } = await loadModule('lib/fineReview.js');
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

test('the process amount falls back to the request when loan_capital is 0 or empty', () => {
    assert.equal(fineProcessLoanAmount('0.00', '120000.00'), '120000.00');
    assert.equal(fineProcessLoanAmount(0, '120000'), '120000.00');
    assert.equal(fineProcessLoanAmount(null, '120000.00'), '120000.00');
    assert.equal(fineProcessLoanAmount('90000.00', '120000.00'), '90000.00');
    assert.equal(fineProcessLoanAmount('0', null), '');
});

const detail = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');

test('Detail passes the fallback amount to the map', () => {
    assert.match(detail, /defaultLoanCapital=\{fineProcessLoanAmount\(fundingProposal\.loan_capital, fundingProposal\.requested_capital\)\}/);
});

test('Detail: the toast guard is the plain mismatch, inside the apply handler', () => {
    const apply = detail.indexOf('const applyFineReview = async');
    const toast = detail.indexOf('if (amountMismatch) {', apply);
    assert.ok(apply > 0 && toast > apply, 'toast guard inside applyFineReview');
    assert.ok(toast < detail.indexOf("message: 'FINE submetida'", apply), 'before the success toast');
    assert.match(detail.slice(toast, toast + 200), /^if \(amountMismatch\) \{\s+handleToast\(\{\s+message: 'Montante da FINE diferente/);
    assert.match(detail, /const amountMismatch = amountField \? fineLoanAmountMismatch\(amountField\.proposed, defaultLoanCapital\) : null;/);
});

test('Detail: the amber line renders from the warning, in the column header, in both branches', () => {
    const hdr = detail.indexOf('{banks.map((bank, index) => (');
    const body = detail.indexOf('{/* Expense Rows */}', hdr);
    const section = detail.slice(hdr, body);
    const re = /\{amountWarningFor\(index\) && \(\s+<span [^>]*data-testid="fine-amount-warning">\{amountWarningFor\(index\)\}<\/span>/g;
    assert.equal((section.match(re) || []).length, 2);
    assert.match(detail, /const amountWarningFor = \(bankIndex\) => fineColumnAmountWarning\(activeScenario, bankIndex, defaultLoanCapital\);/);
});
