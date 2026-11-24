// LF-1596 — a FINE traz um montante diferente do do processo: a gestora é avisada
// ao aplicar e na coluna do mapa (nada é bloqueado nem reescrito).
//
//   node --test tests/js/fineLoanAmountWarning.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { loadModule, loadPageModule, renderPage } from './renderPage.mjs';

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

test('the mismatch is detected to the cent', () => {
    assert.match(fineLoanAmountMismatch('120000,01€', '120000.00').message, /120.000,01.€/);
    assert.equal(fineLoanAmountMismatch('120000,004€', '120000.00'), null);
});

test('the map column warns only when a FINE filled it and the amount differs', () => {
    const sc = { expenses: { valorEmprestimo: ['200000,00€', '200000,00€', '120000,00€'], sourceBankFineId: ['7', '', '9'] } };
    assert.equal(fineColumnAmountWarning(sc, 0, '120000,00€'), `O montante desta coluna (200${NB}000${NB}€) difere do montante do processo (120${NB}000${NB}€). Confirme qual está correto.`);
    assert.equal(fineColumnAmountWarning(sc, 1, '120000,00€'), null, 'hand-typed column: nothing to compare');
    assert.equal(fineColumnAmountWarning(sc, 2, '120000,00€'), null, 'equal amount');
});

// L1 — a linha da coluna lê a célula ATUAL; se a gestora a editou depois de
// aplicar a FINE, o valor já não é «o montante da FINE».
test('a cell edited by hand after the FINE is not called the FINE amount', () => {
    const sc = { expenses: { valorEmprestimo: ['150000,00€'], sourceBankFineId: ['7'] } };
    const w = fineColumnAmountWarning(sc, 0, '120000.00');
    assert.equal(w, `O montante desta coluna (150${NB}000${NB}€) difere do montante do processo (120${NB}000${NB}€). Confirme qual está correto.`);
    assert.doesNotMatch(w, /montante da FINE/);
});

test('the process amount falls back to the request when loan_capital is 0 or empty', () => {
    assert.equal(fineProcessLoanAmount('0.00', '120000.00'), '120000.00');
    assert.equal(fineProcessLoanAmount(0, '120000'), '120000.00');
    assert.equal(fineProcessLoanAmount(null, '120000.00'), '120000.00');
    assert.equal(fineProcessLoanAmount('90000.00', '120000.00'), '90000.00');
    assert.equal(fineProcessLoanAmount('0', null), '');
});

const detail = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');

// M1 — warn-only: o fallback para requested_capital serve SÓ o aviso. O
// defaultLoanCapital (seeds do mapa, colunas da FINE, células a null, deteção
// de seed, pílula «Valor em dívida» do PDF) fica exatamente como na main.
test('Detail keeps the main defaultLoanCapital and passes the fallback only as fineProcessAmount', () => {
    assert.ok(detail.includes('defaultLoanCapital={fundingProposal.loan_capital ? parseFloat(fundingProposal.loan_capital).toFixed(2) : ""}'));
    assert.ok(detail.includes('fineProcessAmount={fineProcessLoanAmount(fundingProposal.loan_capital, fundingProposal.requested_capital)}'));
    // Assinatura + linha da coluna + toast + a prop passada: nada mais o lê.
    assert.equal(detail.match(/fineProcessAmount/g).length, 4);
});

// O que a main passa em defaultLoanCapital (Detail.jsx, prop do SimulationMapCard).
const mainDefaultLoanCapital = (lc) => (lc ? parseFloat(lc).toFixed(2) : '');
const { SimulationMapCard } = await loadPageModule('ProcessManagement/Detail.jsx');
const mapProps = (loanCapital, extra = {}) => ({
    processId: '1', proposalId: 1, canEdit: true,
    defaultLoanCapital: mainDefaultLoanCapital(loanCapital),
    initialScenarios: [{
        index: 0, type: 'fixa', loan_amount: null,
        // CGD veio de uma FINE de 200 000; BPI foi gravado com a célula a null.
        banks: [{ bank_name: 'CGD', loan_amount: '200000,00€', source_bank_fine_id: 7 }, { bank_name: 'BPI', loan_amount: null }],
    }],
    ...extra,
});
const warnings = (html) => [...html.matchAll(/data-testid="fine-amount-warning">([^<]*)</g)].map((m) => m[1]);
const withoutWarnings = (html) => html.replace(/<span [^>]*data-testid="fine-amount-warning">[^<]*<\/span>/g, '');

for (const [label, loanCapital, expected] of [
    ['loan_capital null', null, `120${NB}000${NB}€`],
    ['loan_capital 0', '0.00', `120${NB}000${NB}€`],
    ['loan_capital filled', '90000.00', `90${NB}000${NB}€`],
]) {
    test(`map (${label}): the column warns against the fallback amount and nothing else in the map changes`, () => {
        const main = renderPage(SimulationMapCard, mapProps(loanCapital));
        const pr = renderPage(SimulationMapCard, mapProps(loanCapital, { fineProcessAmount: fineProcessLoanAmount(loanCapital, '120000.00') }));
        assert.deepEqual(warnings(pr), [`O montante desta coluna (200${NB}000${NB}€) difere do montante do processo (${expected}). Confirme qual está correto.`]);
        // Tirando a linha âmbar, o mapa (valores, seeds, células a null) é o mesmo HTML.
        assert.equal(withoutWarnings(pr), withoutWarnings(main));
    });
}

test('Detail: the toast guard is the plain mismatch, inside the apply handler', () => {
    const apply = detail.indexOf('const applyFineReview = async');
    const toast = detail.indexOf('if (amountMismatch) {', apply);
    assert.ok(apply > 0 && toast > apply, 'toast guard inside applyFineReview');
    assert.ok(toast < detail.indexOf("message: 'FINE submetida'", apply), 'before the success toast');
    assert.match(detail.slice(toast, toast + 200), /^if \(amountMismatch\) \{\s+handleToast\(\{\s+message: 'Montante da FINE diferente/);
    assert.match(detail, /const amountMismatch = amountField \? fineLoanAmountMismatch\(amountField\.proposed, fineProcessAmount\) : null;/);
});

test('Detail: the amber line renders from the warning, in the column header, in both branches', () => {
    const hdr = detail.indexOf('{banks.map((bank, index) => (');
    const body = detail.indexOf('{/* Expense Rows */}', hdr);
    const section = detail.slice(hdr, body);
    const re = /\{amountWarningFor\(index\) && \(\s+<span [^>]*data-testid="fine-amount-warning">\{amountWarningFor\(index\)\}<\/span>/g;
    assert.equal((section.match(re) || []).length, 2);
    assert.match(detail, /const amountWarningFor = \(bankIndex\) => fineColumnAmountWarning\(activeScenario, bankIndex, fineProcessAmount\);/);
});
