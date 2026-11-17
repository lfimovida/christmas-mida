// LF-100411 — uma coluna do mapa cuja FINE ainda existe mas já não é dela (a GC
// passou a FINE para outro banco, ou renomeou a coluna para outro banco) conta
// como «sem FINE válida», como no servidor (FineReportWriter →
// SimulationMapService::fineBelongsToColumn). Antes, o JS só olhava para o id:
// o servidor excluía o banco do rascunho da Mida e a página não avisava nem
// pedia confirmação no «Enviar».
//
// Os casos da regra estão em fixtures/fineBelongsToColumn.json e são corridos
// também do lado PHP (FineBelongsToColumnParityTest).
//
//   node --test tests/js/fineOrphanBelongsToColumn.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule, plain } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const { simFineBelongsToColumn, simOrphanedBankNames, simSendFineWarnings } = await loadModule('lib/simulationMap.js');
const dialogModule = await loadModule('Components/ProcessManagement/SendWithoutFineDialog.jsx', { stubModal: true });
const cases = JSON.parse(readFileSync(join(here, 'fixtures', 'fineBelongsToColumn.json'), 'utf8'));

// Cenário preenchido (tem uma taxa), com a proveniência de cada coluna.
const scen = (type, banks, ids) => ({
    type,
    banks,
    expenses: { sourceBankFineId: ids, valorEmprestimo: banks.map(() => '100000') },
    rates: { spread: banks.map(() => '1') },
});

test('a regra da pertença FINE → coluna, caso a caso (os mesmos casos do PHP)', () => {
    // Âncora: há casos dos dois sentidos na tabela.
    assert.ok(cases.some((c) => c.belongs) && cases.some((c) => !c.belongs));
    for (const c of cases) {
        assert.equal(simFineBelongsToColumn({ id: 1, ...c.fine }, c.column), c.belongs, c.case);
    }
});

test('FINE viva reatribuída a outro banco: a coluna passa a órfã', () => {
    const map = [scen('fixa', ['CGD', 'BPI'], ['10', '20'])];
    // Âncora: com a FINE 10 ainda da CGD, nada é órfão.
    assert.deepEqual(simOrphanedBankNames(map, [{ id: 10, bank_name: 'Caixa Geral de Depósitos' }, { id: 20, bank_name: 'BPI' }]), []);
    // A GC muda o banco da FINE 10 para o Santander (assignFineBank).
    assert.deepEqual(simOrphanedBankNames(map, [{ id: 10, bank_name: 'Santander' }, { id: 20, bank_name: 'BPI' }]), ['CGD']);
    // E a confirmação do «Enviar» lista-a.
    assert.deepEqual(simSendFineWarnings(map, [{ id: 10, bank_name: 'Santander' }, { id: 20, bank_name: 'BPI' }], ['Taxa fixa']), [{ label: null, banks: ['CGD'] }]);
});

test('coluna renomeada para outro banco: órfã; a oferta a mais «CGD – Obras» com a sua FINE não conta', () => {
    const fines = [
        { id: 10, bank_name: 'Caixa Geral de Depósitos', offer_label: null },
        { id: 11, bank_name: 'Caixa Geral de Depósitos', offer_label: 'CGD – Obras' },
    ];
    // Âncora: as duas colunas da CGD (principal e oferta a mais) têm FINE válida.
    assert.deepEqual(simOrphanedBankNames([scen('fixa', ['CGD', 'CGD – Obras'], ['10', '11'])], fines), []);
    // A GC renomeia a coluna principal para «BPI»: a FINE da CGD não é dela.
    assert.deepEqual(simOrphanedBankNames([scen('fixa', ['BPI', 'CGD – Obras'], ['10', '11'])], fines), ['BPI']);
});

test('o diálogo do «Enviar» não diz «apagada» a uma FINE que só mudou de banco', () => {
    const Dialog = dialogModule.default;
    const text = plain(renderToStaticMarkup(React.createElement(Dialog, { warnings: [{ label: null, banks: ['CGD'] }], onCancel() {}, onConfirm() {} })));
    // Âncora: o banco está lá.
    assert.match(text, /CGD/);
    assert.match(text, /foi apagada, ou passou para outro banco/);
});
