// LF-100380 — duas FINEs do mesmo banco com o mesmo tipo de taxa (CGD
// «aquisição» e «aquisição + obras», ambas em taxa mista).
//
// 1. O diálogo de revisão pergunta: substituir a FINE existente ou criar um
//    novo cenário de comparação (com nome sugerido pela finalidade da FINE).
// 2. A nova oferta tem a sua própria coluna no mapa, e a FINE principal não
//    escreve por cima dela.
// 3. A página do cliente e o aviso do rascunho tratam cada COLUNA por si.
//
//   node --test tests/js/fineSameBankOffers.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule, loadPage, renderPage } from './renderPage.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const {
    fineOfferColumnName, fineSlotConflicts, fineDefaultOfferLabel, fineTargetColumnIndex, fineBankOptions, fineColumnHasFine, fineColumnOfferCaption,
} = await loadModule('lib/fineReview.js');
const { simDraftFineNotice } = await loadModule('lib/simulationMap.js');
const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

test('nome da oferta: ganha o banco à frente quando não o diz, recusa só o banco', () => {
    assert.equal(fineOfferColumnName('CGD', 'Aquisição + obras'), 'CGD – Aquisição + obras');
    assert.equal(fineOfferColumnName('CGD', '  CGD –  obras '), 'CGD – obras');
    assert.equal(fineOfferColumnName('Caixa Geral de Depósitos', 'CGD obras'), 'CGD obras');
    // Revisão r12: numa coluna «Caixa» (banco desconhecido), «Caixa Geral obras» é
    // a CGD — leva o banco da coluna à frente.
    assert.equal(fineOfferColumnName('Caixa', 'Caixa Geral obras'), 'Caixa – Caixa Geral obras');
    // Só o banco, um alias dele, ou o empréstimo atual: não distinguem nada.
    for (const bad of ['CGD', 'cgd', 'Caixa Geral', '', '   ', 'CGD ATUAL']) {
        assert.equal(fineOfferColumnName('CGD', bad), null, bad);
    }
    // No máximo 60 caracteres (BankFine::OFFER_LABEL_MAX).
    assert.equal(fineOfferColumnName('CGD', 'x'.repeat(100)).length, 60);
});

test('conflitos: a mesma chave do servidor (contacto do banco, ou o mesmo banco pelo nome) e o mesmo cenário', () => {
    const fines = [
        { id: 1, bank_contact_id: 7, bank_name: 'CGD', scenario_type: 'mista' },
        { id: 2, bank_contact_id: 7, bank_name: 'CGD', scenario_type: 'fixa' },
        { id: 3, bank_contact_id: 8, bank_name: 'BPI', scenario_type: 'mista' },
        { id: 4, bank_contact_id: null, bank_name: 'BANCO X', scenario_type: null },
    ];
    assert.deepEqual(fineSlotConflicts(fines, { bankContactId: '7', bankName: 'CGD', scenarioType: 'mista' }).map(f => f.id), [1]);
    assert.deepEqual(fineSlotConflicts(fines, { bankContactId: '7', bankName: 'CGD', scenarioType: 'variavel_6m' }).map(f => f.id), []);
    assert.deepEqual(fineSlotConflicts(fines, { bankContactId: null, bankName: 'BANCO X', scenarioType: '' }).map(f => f.id), [4]);
    // Revisão r10 F1: uma coluna renomeada, sem contacto exato, continua a ser a CGD.
    assert.deepEqual(fineSlotConflicts(fines, { bankContactId: null, bankName: 'CGD – AQUISIÇÃO', scenarioType: 'mista' }).map(f => f.id), [1]);
    // Revisão r11 M1: «CGD ATUAL» (empréstimo atual) não é o lugar das ofertas da CGD.
    assert.deepEqual(fineSlotConflicts(fines, { bankContactId: null, bankName: 'CGD ATUAL', scenarioType: 'mista' }).map(f => f.id), []);
});

test('nome sugerido: a finalidade que a FINE indica, senão «Opção N», nunca um nome já usado', () => {
    const conflicts = [{ id: 1, bank_name: 'CGD', offer_label: null }];
    assert.equal(fineDefaultOfferLabel('CGD', 'Aquisição e obras', conflicts), 'CGD – Aquisição e obras');
    assert.equal(fineDefaultOfferLabel('CGD', '', conflicts), 'CGD – Opção 2');
    const taken = [...conflicts, { id: 2, bank_name: 'CGD', offer_label: 'CGD – Aquisição e obras' }];
    assert.equal(fineDefaultOfferLabel('CGD', 'Aquisição e obras', taken), 'CGD – Aquisição e obras (2)');
});

test('coluna de destino: a FINE principal nunca escreve na coluna da outra oferta', () => {
    const fines = [
        { id: 10, bank_name: 'CGD', offer_label: null },
        { id: 11, bank_name: 'CGD', offer_label: 'CGD – Aquisição + obras' },
    ];
    // A coluna da oferta vem PRIMEIRO: pelo nome canónico, a FINE principal caía nela.
    const scenario = {
        banks: ['CGD – Aquisição + obras', 'BPI', 'CGD'],
        expenses: { sourceBankFineId: ['11', '', '10'] },
    };
    assert.equal(fineTargetColumnIndex(scenario, 'CGD', { fines }), 2);
    // Substituir a oferta: a coluna que ela preencheu.
    assert.equal(fineTargetColumnIndex(scenario, 'CGD', { fineId: '11', fines }), 0);
    // Nova oferta com um nome que ainda não tem coluna: -1 (cria-se).
    assert.equal(fineTargetColumnIndex(scenario, 'CGD', { offerLabel: 'CGD – Terreno', fines }), -1);
    // Nova oferta cuja coluna já existe (sem proveniência): pelo cabeçalho.
    const manual = { banks: ['CGD', 'cgd – aquisição + obras'], expenses: {} };
    assert.equal(fineTargetColumnIndex(manual, 'CGD', { offerLabel: 'CGD – Aquisição + obras', fines }), 1);
    // Revisão r2 L2: com uma oferta a mais viva, uma coluna de outra oferta
    // (sem FINE viva) não é a coluna principal — cria-se uma «CGD».
    assert.equal(fineTargetColumnIndex({ banks: ['CGD – TERRENO'], expenses: {} }, 'CGD', { fines }), -1);
    // Revisão r4 F7: a coluna de uma oferta renomeada para «CGD» continua a ser
    // da oferta (proveniência) — a FINE principal vai para a outra.
    assert.equal(fineTargetColumnIndex({ banks: ['CGD', 'CGD'], expenses: { sourceBankFineId: ['11', ''] } }, 'CGD', { fines }), 1);
    // Revisão r7/r8: a coluna principal renomeada (carimbada com a FINE 10) é
    // a da próxima FINE principal — nada de uma segunda «CGD».
    assert.equal(fineTargetColumnIndex({ type: 'mista', banks: ['CGD – AQUISIÇÃO', 'CGD – Aquisição + obras'], expenses: { sourceBankFineId: ['10', '11'] } }, 'CGD', { fines }), 0);
    // Revisão r10 F6: a única coluna da CGD do separador é a de uma oferta (de
    // outro cenário) sem proveniência — a FINE principal não escreve nela.
    assert.equal(fineTargetColumnIndex({ type: 'fixa', banks: ['CGD – Aquisição + obras'], expenses: {} }, 'CGD', { fines: [{ ...fines[1], scenario_type: 'mista' }] }), -1);
    // Revisão r9 I1: uma coluna carimbada com a principal de OUTRO cenário não é
    // a principal deste (com uma oferta a mais aqui).
    assert.equal(fineTargetColumnIndex({ type: 'mista', banks: ['CGD – FIXA', 'CGD – Aquisição + obras'], expenses: { sourceBankFineId: ['12', '11'] } }, 'CGD', { fines: [...fines.map(f => ({ ...f, scenario_type: 'mista' })), { id: 12, bank_name: 'CGD', scenario_type: 'fixa', offer_label: null }] }), -1);
    // Revisão r5 R5/J1: o fluxo real — «CGD» escolhida, só a coluna «CGD/125.000»
    // no separador, sem ofertas: é essa a coluna (nada de uma segunda).
    assert.equal(fineTargetColumnIndex({ type: 'fixa', banks: ['ATUAL', 'CGD/125.000'], expenses: {} }, 'CGD', { fines: [fines[0]] }), 1);
    // Revisão r5 R2: uma oferta de OUTRO cenário não conta neste separador.
    assert.equal(fineTargetColumnIndex({ type: 'fixa', banks: ['ATUAL', 'CGD/125.000'], expenses: {} }, 'CGD', { fines: [{ ...fines[1], scenario_type: 'mista' }] }), 1);
    // Revisão r3 N1 / r4 F2: sem ofertas a mais, uma coluna feita à mão
    // («CGD/125.000», «CGD Habitação») continua a ser a do banco — nada de
    // colunas duplicadas.
    assert.equal(fineTargetColumnIndex({ banks: ['ATUAL', 'CGD/125.000', 'BPI'], expenses: {} }, 'CGD/125.000', { fines: [fines[0]] }), 1);
    assert.equal(fineTargetColumnIndex({ banks: ['ATUAL', 'CGD Habitação', 'BPI'], expenses: {} }, 'CGD Habitação', { fines: [] }), 1);
    // E a coluna escolhida no dropdown é a certa mesmo com uma oferta viva.
    assert.equal(fineTargetColumnIndex({ banks: ['CGD Habitação', 'CGD – Aquisição + obras'], expenses: { sourceBankFineId: ['', '11'] } }, 'CGD Habitação', { fines }), 0);
    // Sem ofertas a mais, continua a ser a coluna do banco (comportamento de antes).
    assert.equal(fineTargetColumnIndex({ banks: ['BPI', 'Caixa Geral'], expenses: {} }, 'CGD', { fines: [] }), 1);
});

test('o dropdown do banco mostra o cabeçalho que é só o banco, não o de uma oferta', () => {
    // Revisão r3 N1: a oferta vinha primeiro no separador ativo e passava a ser «a CGD».
    assert.deepEqual(fineBankOptions([{ banks: ['BPI', 'CGD – OBRAS'] }, { banks: ['CGD', 'BPI'] }], 0), ['BPI', 'CGD']);
    // Sem cabeçalho só do banco, fica o que há (como antes).
    assert.deepEqual(fineBankOptions([{ banks: ['CGD/125.000', 'CGD/160.000'] }], 0), ['CGD/125.000']);
    // Revisão r5 R2: a única coluna da CGD é a de uma oferta viva → «CGD».
    const offer = [{ id: 11, bank_name: 'CGD', scenario_type: 'mista', offer_label: 'CGD – Obras' }];
    assert.deepEqual(fineBankOptions([{ banks: ['CGD – Obras', 'BPI'] }], 0, offer), ['CGD', 'BPI']);
});

test('nota «sem FINE» do PDF: por coluna, como na página do cliente', () => {
    const fines = [
        { id: 10, bank_name: 'CGD', scenario_type: 'mista', offer_label: null },
        { id: 11, bank_name: 'CGD', scenario_type: 'mista', offer_label: 'CGD – Obras' },
    ];
    const mista = { type: 'mista' };
    assert.equal(fineColumnHasFine(fines, 'CGD', mista), true);
    assert.equal(fineColumnHasFine(fines, 'CGD – Obras', mista), true);
    // Uma coluna de outra oferta sem FINE própria não usa a da CGD principal.
    assert.equal(fineColumnHasFine(fines, 'CGD – Terreno', mista), false);
    assert.equal(fineColumnHasFine([fines[0]], 'CGD – Obras', mista), true, 'sem ofertas a mais, como antes');
    // Revisão r6 F4: uma oferta de OUTRO cenário não muda a regra deste separador.
    assert.equal(fineColumnHasFine([{ ...fines[0], scenario_type: 'fixa' }, fines[1]], 'CGD 125K', { type: 'fixa' }), true);
    assert.equal(fineColumnHasFine(fines, 'BPI', mista), false);
    // E o PDF do mapa usa mesmo esta regra (revisão r7 L3).
    assert.match(detail, /const hasFine = \(bankName\) => fineColumnHasFine\(bankFines, bankName, scen\);/);
    // Revisão r7/r8: a coluna principal renomeada, carimbada com a FINE principal.
    const renamed = { type: 'mista', banks: ['CGD – AQUISIÇÃO', 'CGD – Obras'], expenses: { sourceBankFineId: ['10', '11'] } };
    assert.equal(fineColumnHasFine(fines, 'CGD – AQUISIÇÃO', renamed), true);
    assert.equal(fineColumnHasFine(fines, 'CGD – AQUISIÇÃO', { ...renamed, expenses: {} }), false);
    // Revisão r9 L1: a coluna de uma oferta renomeada, carimbada com a sua FINE.
    const renamedOffer = { type: 'mista', banks: ['CGD', 'CGD – Aq. + Obras'], expenses: { sourceBankFineId: ['10', '11'] } };
    assert.equal(fineColumnHasFine(fines, 'CGD – Aq. + Obras', renamedOffer), true);
});

test('o diálogo pergunta substituir / novo cenário e não submete sem escolha', () => {
    assert.match(detail, /Substituir a FINE existente/);
    assert.match(detail, /Nova coluna neste cenário/);
    assert.match(detail, /<strong>Novo cenário<\/strong>/);
    assert.match(detail, /data-testid="fine-conflict-choice"/);
    // Sem FINE principal no lugar (foi apagada), a nova pode ser a principal.
    assert.match(detail, /Submeter como a FINE principal do banco/);
    assert.match(detail, /disabled=\{fineSubmitting \|\| !fineReview\.bankName \|\| fineChoiceMissing\(fineReview\)\}/);
    assert.match(detail, /fine_action: choice \|\| null/);
    assert.match(detail, /offer_label: choice === 'new_offer' \? fineReview\.offerLabel : null/);
    // A finalidade extraída chega ao diálogo para sugerir o nome.
    assert.match(detail, /purpose: data\?\.fine_purpose \|\| ''/);
});

test('«Carregar FINE» sem análise também pergunta substituir / novo cenário', () => {
    // One module-level component for both dialogs (never declared inside another).
    assert.match(detail, /^function FineConflictChoice\(/m);
    assert.equal(detail.split('<FineConflictChoice').length - 1, 2);
    const card = detail.slice(detail.indexOf('function BanksProcessCard('));
    assert.match(card, /fineSlotConflicts\(fines, \{ bankContactId: pendingFineBankId, bankName: pendingFineBankName, scenarioType: pendingFineScenario \|\| null \}\)/);
    assert.match(card, /disabled=\{uploading \|\| pendingFineChoiceMissing\}/);
    assert.match(card, /payload\.fine_action = pendingFineChoice\.fineChoice;/);
    // Changing the bank or the scenario restarts the choice.
    assert.equal(card.split('setPendingFineChoice(NO_FINE_CHOICE); }}').length - 1, 2);
});

test('o nome do novo cenário pode ser apagado: a sugestão só entra ao escolher a opção', () => {
    const fn = detail.slice(detail.indexOf('const changeFineChoice = (patch) => {'), detail.indexOf('// LF-100211 (U1)'));
    // The default is keyed on the CHOICE being made, not on the field being empty.
    assert.match(fn, /if \(patch\.fineChoice === 'new_offer' && !next\.offerLabel\) \{/);
    assert.doesNotMatch(fn, /if \(next\.fineChoice === 'new_offer' && !next\.offerLabel\)/);
});

test('submete ANTES de mexer no mapa: um 409 não deixa valores na coluna errada', () => {
    const fn = detail.slice(detail.indexOf('const applyFineReview = async () => {'));
    const submitAt = fn.indexOf("route('process.fines.submit-analysed'");
    // LF-1163: the FINE's values reach the map through simFineApplyCell.
    const writeAt = fn.indexOf('simFineApplyCell(clone, f.bucket, f.col, col, f.proposed);');
    assert.ok(submitAt > 0 && writeAt > 0);
    assert.ok(submitAt < writeAt, 'o envio tem de vir antes da escrita no mapa');
    // O 409 reabre a escolha e sai sem aplicar.
    assert.match(fn, /res\?\.status === 409 && res\.data\?\.code === 'fine_conflict'/);
    // A nova coluna nasce com o nome da oferta, e as cotações do seguro voltam
    // à coluna pelo cabeçalho exato.
    assert.match(fn, /simAppendBankColumn\(clone, columnName, fineColumnSeeds\)/);
    assert.match(detail, /const col = \(clone\.banks \|\| \[\]\)\.indexOf\(t\.columnName\);/);
});

test('aviso do rascunho: a exclusão de uma coluna da CGD não cobre a outra', () => {
    const notice = simDraftFineNotice(['CGD', 'CGD – Aquisição + obras'], ['CGD – Aquisição + obras']);
    assert.deepEqual(notice.excluded, ['CGD – Aquisição + obras']);
    assert.deepEqual(notice.stale, ['CGD']);
});

test('página do cliente: cada coluna da CGD com a SUA FINE', async () => {
    const BankChoice = await loadPage('Public/BankChoice.jsx');
    const bank = (name, prestacao) => ({ bank_name: name, prestacao, duracao: '30', seguro_vida: '40,00€', multirriscos: '20,00€' });
    const props = (finesByBank) => ({
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [{
            index: 0, name: null, type: 'mista', loan_amount: '200000,00€',
            banks: [bank('CGD', '800,00€'), bank('CGD – Aquisição + obras', '950,00€')],
            finesByBank,
        }],
        defaultScenarioIndex: 0,
        defaultView: 'mensal',
    });

    const both = renderPage(BankChoice, props({ CGD: 10, 'CGD – Aquisição + obras': 11 }));
    assert.ok(both.includes('aria-label="Selecionar CGD"'));
    assert.ok(both.includes('aria-label="Selecionar CGD – Aquisição + obras"'));
    // Um «Ver FINE» por coluna.
    assert.equal(both.split('/__route__/public.bank-choice.fine').length - 1, 2);

    // Só a oferta principal tem FINE: a de obras não pode ser escolhida por
    // causa da outra (antes a comparação canónica dizia «CGD tem FINE»).
    const one = renderPage(BankChoice, props({ CGD: 10 }));
    assert.ok(one.includes('aria-label="Selecionar CGD"'), 'âncora: a CGD principal continua selecionável');
    assert.ok(!one.includes('aria-label="Selecionar CGD – Aquisição + obras"'));
    assert.equal(one.split('/__route__/public.bank-choice.fine').length - 1, 1);
});

test('cabeçalhos do mapa: duas colunas do mesmo banco dizem qual é a oferta', () => {
    // Validation 29/09 (finding 5): long bank names truncate both headers identically.
    const banks = ['CCAM DOURO E SABOR C R L', 'CCAM DOURO E SABOR C R L – Aquisição + obras', 'CGD', 'BCP ATUAL', 'BCP'];
    assert.equal(fineColumnOfferCaption(banks, 1), 'Aquisição + obras');
    assert.equal(fineColumnOfferCaption(banks, 0), 'principal');
    // A bank with a single column needs no caption; the current loan is never an offer.
    assert.equal(fineColumnOfferCaption(banks, 2), null);
    assert.equal(fineColumnOfferCaption(banks, 3), null);
    assert.equal(fineColumnOfferCaption(banks, 4), null);
    assert.equal(fineColumnOfferCaption(['CGD – Aquisição', 'CGD – Obras'], 0), 'Aquisição');
    // The header shows the full name on hover and the caption under it.
    assert.match(detail, /title=\{bank \|\| undefined\}/);
    assert.match(detail, /fineColumnOfferCaption\(banks, index\)/);
});
