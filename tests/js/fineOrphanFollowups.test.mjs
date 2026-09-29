// LF-100233 — bancos cuja FINE de origem já não existe (revisão do merge train).
//
// 1. O aviso junto ao rascunho usa só o cenário ATIVO: a mesma CGD pode ter a
//    FINE apagada num separador e viva noutro (o servidor decide por cenário).
// 2. Reenviar uma FINE remapeia as colunas que apontavam para a anterior.
// 3. O aviso só diz «excluído» do que o servidor excluiu DESTE rascunho; o
//    resto é «gera de novo».
// 4. Gravar o mapa antes de gerar/enviar só dá «ok» quando a gravação ficou
//    mesmo feita — um 500 não é sucesso.
//
//   node --test tests/js/fineOrphanFollowups.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const lib = await loadModule('lib/simulationMap.js');
const { simOrphanedBankNames, simRemapSourceFineIds, simDraftFineNotice } = lib;
const { flushSimMapSave } = await loadModule('lib/simMapFlush.js');

const scenario = (banks, ids) => ({ banks, expenses: { sourceBankFineId: ids } });

test('órfãos por cenário: a CGD órfã na «fixa» não é órfã na «variável»', () => {
    const fixa = scenario(['CGD', 'BPI'], ['10', '']);
    const variavel = scenario(['CGD'], ['11']);
    const fines = [{ id: 11, bank_name: 'CGD' }];
    // Âncora: na «fixa» a CGD (FINE 10 apagada) é órfã.
    assert.deepEqual(simOrphanedBankNames([fixa], fines), ['CGD']);
    assert.deepEqual(simOrphanedBankNames([variavel], fines), []);
    // E o detalhe do processo passa só o cenário ativo (não todos).
    const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(detail, /simOrphanedBankNames\(scenarios\[activeIdx\] \? \[scenarios\[activeIdx\]\] : \[\], bankFines\)/);
    assert.doesNotMatch(detail, /simOrphanedBankNames\(scenarios, bankFines\)/);
});

test('reenviar remapeia todas as colunas da FINE substituída, em qualquer cenário', () => {
    const before = [scenario(['CGD', 'BPI'], ['10', '20']), scenario(['CGD'], ['10']), scenario(['NOVOBANCO'], [''])];
    const after = simRemapSourceFineIds(before, [10], 99);
    assert.deepEqual(after.map((s) => s.expenses.sourceBankFineId), [['99', '20'], ['99'], ['']]);
    // Não muta, e sem nada a remapear devolve o mesmo objeto.
    assert.deepEqual(before[0].expenses.sourceBankFineId, ['10', '20']);
    assert.equal(simRemapSourceFineIds(before, [], 99), before);
    assert.equal(simRemapSourceFineIds(before, [77], 99), before);
    // E o envio da FINE usa-o com os ids que o servidor diz ter substituído.
    const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(detail, /const replacedIds = data\?\.replaced_fine_ids \|\| \[\];/);
    assert.match(detail, /simRemapSourceFineIds\(prev, replacedIds, newFineId\)/);
});

test('o aviso só diz «excluído» do que o servidor excluiu deste rascunho', () => {
    // Rascunho gerado agora, com a BPI excluída pelo servidor.
    assert.deepEqual(simDraftFineNotice(['BPI'], ['BPI']), { excluded: ['BPI'], stale: [] });
    // Rascunho vindo da base de dados (null): nada se pode dizer «excluído».
    assert.deepEqual(simDraftFineNotice(['BPI'], null), { excluded: [], stale: ['BPI'] });
    // FINE apagada depois de gerar: o rascunho ainda a inclui.
    assert.deepEqual(simDraftFineNotice(['BPI', 'CGD'], ['BPI']), { excluded: ['BPI'], stale: ['CGD'] });
    // O cartão do relatório desenha os dois avisos a partir disto, não da lista crua.
    const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(detail, /simDraftFineNotice\(orphanedBankNames, draftExcludedBanks\)/);
    assert.match(detail, /\{draftFineNotice\.excluded\.join\(', '\)\}/);
    assert.doesNotMatch(detail, /\{orphanedBankNames\.join\(/);
});

test('o id da FINE vindo do servidor é string, como o que o frontend carimba', () => {
    // Um número (42) contra o "42" carimbado mudava a chave do payload sem mudar
    // nada, e a guarda do separador pendente (#190) nunca se limpava.
    const sc = lib.simScenarioFromBackend({ name: 'C1', banks: [{ bank_name: 'CGD', source_bank_fine_id: 42 }, { bank_name: 'BPI', source_bank_fine_id: null }] }, '100000');
    assert.deepEqual(sc.expenses.sourceBankFineId, ['42', '']);
    // E o carimbo depois de submeter também é string (o outro lado da mesma chave).
    const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');
    assert.match(detail, /clone\.expenses\.sourceBankFineId\[col\] = String\(newFineId\);/);
});

const refs = (saving = false, conflict = false, savedKey = 'old') => ({
    savingRef: { current: saving }, conflictRef: { current: conflict }, savedKeyRef: { current: savedKey },
});
const sleep = async () => {};

test('gravar antes de gerar/enviar: sucesso só quando a chave gravada é a do ecrã', async () => {
    // Âncora: uma gravação bem-sucedida devolve true.
    let r = refs();
    assert.equal(await flushSimMapSave({ ...r, currentKey: () => 'new', canSave: true, sleep,
        doSave: async () => { r.savedKeyRef.current = 'new'; } }), true);
    // Um 500/422/rede: o doSave não mexe na chave nem marca conflito → false.
    r = refs();
    assert.equal(await flushSimMapSave({ ...r, currentKey: () => 'new', canSave: true, sleep, doSave: async () => {} }), false);
    // Conflito (409) → false.
    r = refs();
    assert.equal(await flushSimMapSave({ ...r, currentKey: () => 'new', canSave: true, sleep,
        doSave: async () => { r.conflictRef.current = true; } }), false);
    // Nada por gravar → true sem chamar o doSave.
    r = refs(false, false, 'same');
    let called = false;
    assert.equal(await flushSimMapSave({ ...r, currentKey: () => 'same', canSave: true, sleep, doSave: async () => { called = true; } }), true);
    assert.equal(called, false);
});
