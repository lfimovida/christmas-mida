// LF-100233 (substitui o #427, opção 2 do André) — colunas cuja FINE de origem
// foi apagada: NADA no PDF do cliente; o «Enviar» do relatório pede
// confirmação à GC, por cenário (a mesma CGD pode ter a FINE apagada num
// separador e viva noutro).
//
//   node --test tests/js/sendWithoutFineConfirm.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule, plain } from './renderPage.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const { simSendFineWarnings, simScenarioLabels } = await loadModule('lib/simulationMap.js');
const Dialog = (await loadModule('Components/ProcessManagement/SendWithoutFineDialog.jsx', { stubModal: true })).default;
const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

// Cenário preenchido (tem uma taxa), com a proveniência de cada coluna.
const scen = (type, banks, ids) => ({
    type,
    banks,
    expenses: { sourceBankFineId: ids, valorEmprestimo: banks.map(() => '100000') },
    rates: { spread: banks.map(() => '1') },
});
const empty = (banks, ids) => ({ type: null, banks, expenses: { sourceBankFineId: ids }, rates: {} });

test('por cenário: a CGD sem FINE na «fixa» e com FINE na «variável» só aparece na «fixa»', () => {
    const scenarios = [scen('fixa', ['CGD', 'BPI'], ['10', '20']), scen('variavel', ['CGD', 'NOVOBANCO'], ['11', ''])];
    const fines = [{ id: 11, bank_name: 'CGD' }, { id: 20, bank_name: 'BPI' }];
    const labels = simScenarioLabels(scenarios);
    const w = simSendFineWarnings(scenarios, fines, labels);
    // Âncora: a CGD da «fixa» (FINE 10 apagada) é listada, com o rótulo do separador.
    assert.deepEqual(w, [{ label: labels[0], banks: ['CGD'] }]);
    assert.notEqual(labels[0], labels[1]);
    // Coluna preenchida à mão (sem id) nunca conta; FINE viva também não.
    assert.deepEqual(simSendFineWarnings(scenarios, [{ id: 10, bank_name: 'CGD' }, { id: 11, bank_name: 'CGD' }, { id: 20, bank_name: 'BPI' }], labels), []);
});

test('um só cenário preenchido: sem rótulo (a regra do PDF); cenários vazios não seguem no PDF e não contam', () => {
    const scenarios = [scen('fixa', ['BPI', 'UCI'], ['20', '30']), empty(['CGD'], ['99'])];
    const w = simSendFineWarnings(scenarios, [{ id: 30, bank_name: 'UCI' }], ['Taxa Fixa', 'Outro']);
    assert.deepEqual(w, [{ label: null, banks: ['BPI'] }]);
});

test('o diálogo lista cada cenário e os bancos, com Cancelar e Enviar mesmo assim', () => {
    const html = renderToStaticMarkup(React.createElement(Dialog, {
        warnings: [{ label: 'Taxa Fixa', banks: ['CGD', 'BPI'] }, { label: 'Taxa Mista 2', banks: ['UCI'] }],
        onCancel: () => {},
        onConfirm: () => {},
    }));
    const text = plain(html);
    assert.match(html, /role="dialog"/);
    assert.match(text, /Taxa Fixa: CGD, BPI/);
    assert.match(text, /Taxa Mista 2: UCI/);
    assert.match(text, /Cancelar/);
    assert.match(text, /Enviar mesmo assim/);
    // Sem avisos, nada se desenha.
    assert.equal(renderToStaticMarkup(React.createElement(Dialog, { warnings: [] })), '');
    assert.equal(renderToStaticMarkup(React.createElement(Dialog, { warnings: null })), '');
});

test('o «Enviar» passa pela confirmação; o «Guardar Rascunho» e o PDF não', () => {
    // O botão Enviar chama o portão, não o envio direto.
    assert.match(detail, /<Button type="button" onClick=\{requestSend\} disabled=\{busy\}[^>]*>\s*\{busy \? \(<><FaSpinner className="animate-spin" \/> A processar…<\/>\) : 'Enviar'\}/);
    assert.doesNotMatch(detail, /onClick=\{\(\) => saveReport\('send'\)\}/);
    // O portão: com avisos abre o diálogo e NÃO envia; sem avisos envia.
    const gate = detail.match(/const requestSend = \(\) => \{([\s\S]*?)\n    \};/);
    assert.ok(gate, 'requestSend existe');
    assert.match(gate[1], /if \(warnings\.length\) \{\s*setSendFineWarnings\(warnings\);\s*return;\s*\}\s*saveReport\('send'\);/);
    // Os avisos vêm de TODOS os cenários (os que seguem no PDF), não só do ativo.
    assert.match(detail, /\(\) => simSendFineWarnings\(scenarios, bankFines, scenarioLabels\)/);
    // A fiação até ao clique (sem ela o diálogo nunca aparecia e o resto
    // continuava verde): o getter é guardado e passado ao cartão do relatório,
    // e «Enviar mesmo assim» envia de facto.
    assert.match(detail, /sendFineWarningsRef\.current = sendFineWarningsFn \|\| null;/);
    assert.match(detail, /getSendFineWarnings=\{\(\) => \(sendFineWarningsRef\.current \? sendFineWarningsRef\.current\(\) : \[\]\)\}/);
    assert.match(detail, /const confirmSendWithoutFine = \(\) => \{\s*setSendFineWarnings\(null\);\s*saveReport\('send'\);\s*\};/);
    assert.match(detail, /<SendWithoutFineDialog\s+warnings=\{sendFineWarnings\}\s+onCancel=\{\(\) => setSendFineWarnings\(null\)\}\s+onConfirm=\{confirmSendWithoutFine\}/);
    const dialogSrc = readFileSync(join(root, 'resources/js/Components/ProcessManagement/SendWithoutFineDialog.jsx'), 'utf8');
    assert.match(dialogSrc, /onClick=\{onConfirm\}[^>]*>\s*Enviar mesmo assim/);
    assert.match(dialogSrc, /onClick=\{onCancel\}[^>]*>\s*Cancelar/);
    // O PDF do mapa não recebe nada disto (o #427 punha lá o aviso).
    const pdf = readFileSync(join(root, 'resources/js/Components/ProcessManagement/SimulationMapPdfGenerator.jsx'), 'utf8');
    assert.doesNotMatch(pdf, /Sem FINE válida|orphanedBankNames/);
});
