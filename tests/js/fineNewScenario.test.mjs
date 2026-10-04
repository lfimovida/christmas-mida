// LF-1467 — «Novo cenário» na caixa de conflito da FINE: três saídas
// (Substituir · Nova coluna neste cenário · Novo cenário), com nome editável.
//
//   node --test tests/js/fineNewScenario.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const {
    fineDefaultScenarioName, fineGroupTargets, fineSlotConflicts, fineNewScenario, fineTargetColumnIndex, fineColumnHasFine,
} = await loadModule('lib/fineReview.js');
const { simScenarioLabel, simScenarioLabels, simMatchingScenarioIndex, simScenarioFromBackend } = await loadModule('lib/simulationMap.js');
const detail = readFileSync(join(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

const tab = (type, extra = {}) => ({ name: '', type, banks: ['CGD'], expenses: { valorAquisicao: [''], sourceBankFineId: [''] }, rates: {}, ...extra });

test('nome sugerido: «<tipo de taxa> <n>», a seguir aos cenários desse tipo', () => {
    assert.equal(fineDefaultScenarioName([tab('mista')], 'mista'), 'Taxa mista 2');
    assert.equal(fineDefaultScenarioName([tab('mista'), tab('fixa')], 'mista'), 'Taxa mista 2');
    assert.equal(fineDefaultScenarioName([tab('mista'), tab('mista', { key: 'k', name: 'Taxa mista 2' })], 'mista'), 'Taxa mista 3');
    assert.equal(fineDefaultScenarioName([tab('fixa')], 'fixa'), 'Taxa fixa 2');
    // Sem tipo, e nunca um nome que já é de um separador.
    assert.equal(fineDefaultScenarioName([tab(null, { name: 'Cenário 2' })], null), 'Cenário 3');
    assert.equal(fineDefaultScenarioName([tab(null), tab(null, { name: 'Cenário 3' })], null), 'Cenário 4');
});

test('o nome de um cenário extra manda no separador; os de sempre mostram o tipo', () => {
    const plain = tab('mista', { name: 'resto antigo' });
    const extra = tab('mista', { key: 'k1', name: ' Aquisição + obras ' });
    assert.equal(simScenarioLabel(plain), 'Taxa mista');
    assert.equal(simScenarioLabel(extra), 'Aquisição + obras');
    // Sem nome, um cenário extra volta ao rótulo do tipo (renomear para vazio não parte nada).
    assert.equal(simScenarioLabel(tab('mista', { key: 'k1', name: '  ' })), 'Taxa mista');
    // Nos separadores: o de sempre fica «Taxa mista 1» e o extra mostra o seu nome.
    assert.deepEqual(simScenarioLabels([plain, extra]), ['Taxa mista 1', 'Aquisição + obras']);
});

test('a chave do cenário vem do servidor e identifica o separador mesmo renomeado', () => {
    const back = simScenarioFromBackend({ name: 'Taxa mista 2', type: 'mista', key: 'k1', banks: [{ bank_name: 'CGD' }] }, '100000');
    assert.equal(back.key, 'k1');
    assert.equal(simScenarioFromBackend({ type: 'mista', banks: [{ bank_name: 'CGD' }] }, '100000').key, null);
    const scenarios = [tab('mista'), tab('mista', { key: 'k1', name: 'Outro nome' })];
    // O que estava aberto era o extra (agora com outro nome, noutra posição).
    assert.equal(simMatchingScenarioIndex([scenarios[1], scenarios[0]], { type: 'mista', key: 'k1', name: 'Antes' }, 0), 0);
    // E o de sempre não é apanhado pelo extra só por ter o mesmo tipo.
    assert.equal(simMatchingScenarioIndex([scenarios[1], scenarios[0]], { type: 'mista', key: null, name: '' }, 0), 1);
});

test('conflitos: um cenário extra do mesmo tipo é outro lugar', () => {
    const fines = [
        { id: 1, bank_name: 'CGD', scenario_type: 'mista', scenario_key: null },
        { id: 2, bank_name: 'CGD', scenario_type: 'mista', scenario_key: 'k1' },
    ];
    assert.deepEqual(fineSlotConflicts(fines, { bankName: 'CGD', scenarioType: 'mista' }).map(f => f.id), [1]);
    assert.deepEqual(fineSlotConflicts(fines, { bankName: 'CGD', scenarioType: 'mista', scenarioKey: 'k1' }).map(f => f.id), [2]);
    // O BPI no cenário extra não tem conflito.
    assert.deepEqual(fineSlotConflicts(fines, { bankName: 'BPI', scenarioType: 'mista', scenarioKey: 'k1' }), []);
});

test('destino do bloco: «Novo cenário» abre separador novo; a escolha de um extra entra nele; o resto como antes', () => {
    const groups = [{ type: 'mista' }];
    const base = [tab('mista')];
    // Sem escolha: o separador de sempre (comportamento de antes).
    assert.deepEqual(fineGroupTargets(base, groups, 0), [{ kind: 'existing', idx: 0 }]);
    // Novo cenário: separador novo, mesmo havendo um da mesma taxa.
    assert.deepEqual(fineGroupTargets(base, groups, 0, { scenarioType: 'mista', newScenario: true }), [{ kind: 'new', idx: -1, extra: true }]);
    // Um extra existente: só entra nele quem o escolhe…
    const withExtra = [tab('mista'), tab('mista', { key: 'k1', name: 'Taxa mista 2' })];
    assert.deepEqual(fineGroupTargets(withExtra, groups, 0, { scenarioType: 'mista', targetKey: 'k1' }), [{ kind: 'existing', idx: 1 }]);
    // …e sem escolha, a FINE nunca cai no extra por ser «o 2.º separador do tipo».
    assert.deepEqual(fineGroupTargets(withExtra, groups, 0), [{ kind: 'existing', idx: 0 }]);
    assert.deepEqual(fineGroupTargets(withExtra, [{ type: 'mista' }, { type: 'mista' }], 0), [{ kind: 'existing', idx: 0 }, { kind: 'new', idx: -1 }]);
    // Uma chave que já não existe (separador apagado): cai no de sempre.
    assert.deepEqual(fineGroupTargets(base, groups, 0, { scenarioType: 'mista', targetKey: 'apagado' }), [{ kind: 'existing', idx: 0 }]);
    // Só o bloco do tipo confirmado vai para o cenário novo.
    assert.deepEqual(
        fineGroupTargets([tab('mista'), tab('fixa')], [{ type: 'fixa' }, { type: 'mista' }], 0, { scenarioType: 'mista', newScenario: true }),
        [{ kind: 'existing', idx: 1 }, { kind: 'new', idx: -1, extra: true }],
    );
});

test('o separador novo nasce com a chave e o nome, e só com a coluna ATUAL', () => {
    const source = { name: '', type: 'mista', banks: ['CGD', 'BCP ATUAL'], expenses: { valorAquisicao: ['1', '2'] }, rates: { spread: ['', ''] } };
    const fresh = fineNewScenario(source, 'mista', { key: 'k9', name: 'Taxa mista 2' });
    assert.equal(fresh.key, 'k9');
    assert.equal(fresh.name, 'Taxa mista 2');
    assert.deepEqual(fresh.banks, ['BCP ATUAL']);
    // Sem chave, é o separador de antes: nenhuma chave no objeto.
    assert.equal('key' in fineNewScenario(source, 'mista'), false);
});

test('as FINEs de um cenário extra só servem esse cenário (coluna de destino e «tem FINE»)', () => {
    const fines = [
        { id: 1, bank_name: 'CGD', scenario_type: 'mista', scenario_key: null },
        { id: 2, bank_name: 'CGD', scenario_type: 'mista', scenario_key: 'k1' },
    ];
    const main = tab('mista');
    const extra = tab('mista', { key: 'k1', name: 'Taxa mista 2' });
    assert.equal(fineColumnHasFine(fines, 'CGD', main), true);
    assert.equal(fineColumnHasFine([fines[1]], 'CGD', main), false);
    assert.equal(fineColumnHasFine([fines[0]], 'CGD', extra), false);
    assert.equal(fineColumnHasFine([fines[1]], 'CGD', extra), true);
    assert.equal(fineTargetColumnIndex(extra, 'CGD', { fines }), 0);
});

test('o diálogo: três opções com o que fazem, o nome editável e o pedido ao servidor', () => {
    assert.match(detail, /<strong>Substituir a FINE existente<\/strong>/);
    assert.match(detail, /<strong>Nova coluna neste cenário<\/strong>/);
    assert.match(detail, /<strong>Novo cenário<\/strong>/);
    // A promessa enganadora saiu.
    assert.doesNotMatch(detail, /Criar um novo cenário de comparação<\/strong>/);
    // Só o diálogo da análise oferece o cenário novo (o carregamento manual não abre separadores).
    assert.equal(detail.split('allowNewScenario\n').length - 1, 1);
    assert.match(detail, /scenario_name: choice === 'new_scenario' \? fineReview\.scenarioName\.trim\(\) : null/);
    assert.match(detail, /scenario_key: fineReview\.scenarioKey \|\| null/);
    // O botão fica desativado sem nome; a sugestão entra ao escolher a opção, nunca ao escrever.
    assert.match(detail, /if \(review\.fineChoice === 'new_scenario'\) return String\(review\.scenarioName \|\| ''\)\.trim\(\) === '';/);
    assert.match(detail, /if \(patch\.fineChoice === 'new_scenario' && !String\(next\.scenarioName \|\| ''\)\.trim\(\)\) \{\s*next\.scenarioName = fineDefaultScenarioName\(/);
    // Renomear mais tarde: o campo do separador aparece para um cenário extra, e a chave segue no autosave.
    assert.match(detail, /canEdit && \(\(isTransfer && !activeScenario\.type\) \|\| activeScenario\.key\)/);
    assert.match(detail, /key: s\.key \|\| null,/);
});
