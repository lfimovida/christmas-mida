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
    fineDefaultScenarioName, fineTargetScenarioOptions, fineGroupTargets, fineSlotConflicts, fineNewScenario, fineTargetColumnIndex, fineColumnHasFine,
} = await loadModule('lib/fineReview.js');
const { simScenarioLabel, simScenarioLabels, simMatchingScenarioIndex, simScenarioFromBackend, simTokenAfterServerTab, simMergeReturnedColumns } = await loadModule('lib/simulationMap.js');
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
    // Nos separadores: o de sempre fica «Taxa mista» (como o cliente, o relatório e a
    // Mida o veem) e o extra mostra o seu nome. Os de sempre repetidos continuam numerados.
    assert.deepEqual(simScenarioLabels([plain, extra]), ['Taxa mista', 'Aquisição + obras']);
    assert.deepEqual(simScenarioLabels([tab('outros'), tab('outros')]), ['Outros 1', 'Outros 2']);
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

test('apagar um separador extra com FINEs pede confirmação na app e a lista diz o cenário', () => {
    assert.match(detail, /const count = key \? \(bankFines \|\| \[\]\)\.filter\(f => f\.scenario_key === key\)\.length : 0;/);
    assert.match(detail, /if \(count > 0\) \{\s*setRemoveScenarioAsk\(/);
    assert.match(detail, /data-testid="remove-scenario-confirm"/);
    assert.match(detail, /voltam ao cenário base/);
    assert.match(detail, /\{f\.scenario_name \? ` · \$\{f\.scenario_name\}` : ''\}/);
});

test('com DOIS cenários extra do mesmo tipo, a escolha encaminha para o certo', () => {
    const three = [tab('mista'), tab('mista', { key: 'k1', name: 'A' }), tab('mista', { key: 'k2', name: 'B' })];
    const groups = [{ type: 'mista' }];
    assert.deepEqual(fineGroupTargets(three, groups, 0, { scenarioType: 'mista', targetKey: 'k2' }), [{ kind: 'existing', idx: 2 }]);
    assert.deepEqual(fineGroupTargets(three, groups, 0, { scenarioType: 'mista', targetKey: 'k1' }), [{ kind: 'existing', idx: 1 }]);
    assert.deepEqual(fineGroupTargets(three, groups, 0, { scenarioType: 'mista' }), [{ kind: 'existing', idx: 0 }]);
});

test('o seletor de separador: um valor por opção, e só o primeiro sem chave', () => {
    const scenarios = [tab('outros'), tab('outros'), tab('outros', { key: 'k1', name: 'X' }), tab('fixa')];
    assert.deepEqual(fineTargetScenarioOptions(scenarios, 'outros'), [{ key: '', idx: 0 }, { key: 'k1', idx: 2 }]);
    // Dois «Outros» antigos e nada mais: nada a escolher (as duas opções teriam o mesmo valor).
    assert.equal(fineTargetScenarioOptions([tab('outros'), tab('outros')], 'outros').length, 1);
});

test('renomear um separador extra: o campo corrige nome vazio ou repetido ao sair', () => {
    assert.match(detail, /if \(norm === '' \|\| clash\) \{\s*setActive\(s => \{ s\.name = fineDefaultScenarioName\(others, s\.type \|\| null\); \}\);/);
});

test('o token do mapa só segue o separador do servidor se era a versão de antes dele (revisão A r2 HIGH-1)', () => {
    // O nosso token é o de antes: adota-se a versão com o separador.
    assert.equal(simTokenAfterServerTab(34, { map_version: 37, base_version: 34 }), 37);
    // Outra GC gravou (36) entretanto: fica o 34, o próximo autosave dá 409.
    assert.equal(simTokenAfterServerTab(34, { map_version: 37, base_version: 36 }), 34);
    // Sem resposta completa, nada muda.
    assert.equal(simTokenAfterServerTab(34, { map_version: 37 }), 34);
    assert.equal(simTokenAfterServerTab(0, { map_version: 5, base_version: 0 }), 5);
    // O editor usa-o (e não um Math.max às cegas).
    assert.match(detail, /simTokenAfterServerTab\(mapVersionRef\.current, data\?\.scenario\)/);
    assert.doesNotMatch(detail, /Math\.max\(mapVersionRef\.current \?\? 0, data\.scenario\.map_version\)/);
});

test('o editor mostra o nome que o servidor acertou e relê as FINEs devolvidas', () => {
    assert.match(detail, /data\?\.scenario_names/);
    // As colunas copiadas já foram juntas ao estado: relê-se só a lista de FINEs.
    assert.match(detail, /returned_fine_ids[\s\S]{0,160}router\.reload\(\{ only: \['bankFines'\] \}\)/);
});

test('cliente: um banco que enviou a FINE mas tem a coluna vazia nunca é «ainda não enviou a FINE»', async () => {
    const { simBuildView, simScenarioFromBackend: fromBackend } = await loadModule('lib/simulationMap.js');
    const choice = readFileSync(join(root, 'resources/js/Pages/Public/BankChoice.jsx'), 'utf8');
    assert.match(choice, /simBuildView\(scenarioState, view, \{ hasFine: bankSentFine \}\)/);
    assert.match(choice, /activeScenario\.banksWithFine\.some/);
    // A nota usa a função que lhe dão: com o BPI na lista dos que enviaram, não diz «ainda não enviou».
    const sc = fromBackend({ type: 'mista', banks: [{ bank_name: 'CGD', prestacao: '800,00', seguro_vida: '40,00', multirriscos: '20,00' }, { bank_name: 'BPI' }] }, '');
    const sent = simBuildView(sc, 'mensal', { hasFine: (b) => b === 'BPI' || b === 'CGD' });
    assert.doesNotMatch(sent.incompleteNote || '', /BPI ainda não enviou/);
    const notSent = simBuildView(sc, 'mensal', { hasFine: (b) => b === 'CGD' });
    assert.match(notSent.incompleteNote || '', /BPI ainda não enviou/);
});

test('as colunas copiadas pelo servidor entram no separador base antes de adotar a versão (revisão A r4 MED)', () => {
    const base = simScenarioFromBackend({ type: 'mista', banks: [{ bank_name: 'CGD', prestacao: '800,00' }] }, '', '');
    const other = simScenarioFromBackend({ type: 'fixa', banks: [{ bank_name: 'CGD', prestacao: '700,00' }] }, '', '');
    const returned = [{ scenario_type: 'mista', bank: { bank_name: 'BPI – Obras', prestacao: '999,00', seguro_vida: '40,00', spread: '1,10', source_bank_fine_id: 43, impostos_escritura: '900,00', impostos_escritura_proprio: 1 } }];

    const merged = simMergeReturnedColumns([other, base], returned);

    // Só o separador base do tipo; o de outro tipo fica igual.
    assert.equal(merged[0], other);
    assert.deepEqual(merged[1].banks, ['CGD', 'BPI – Obras']);
    assert.deepEqual(merged[1].expenses.prestacao, ['800,00', '999,00']);
    assert.deepEqual(merged[1].expenses.sourceBankFineId, ['', '43']);
    assert.deepEqual(merged[1].expenses.impostosEscritura, ['', '900,00']);
    assert.deepEqual(merged[1].rates.spread, ['', '1,10']);
    // Todas as listas por coluna ficam alinhadas com os bancos: o payload do autosave
    // (buildSimMapPayload lê cada uma pelo índice da coluna) leva a coluna nova.
    for (const group of [merged[1].expenses, merged[1].rates]) {
        for (const [k, v] of Object.entries(group)) assert.equal(v.length, 2, k);
    }
    // Repetir não duplica (a resposta e o setScenarios podem correr os dois).
    assert.deepEqual(simMergeReturnedColumns(merged, returned)[1].banks, ['CGD', 'BPI – Obras']);
    // Sem colunas, o mesmo array.
    const same = [base];
    assert.equal(simMergeReturnedColumns(same, []), same);
    // O editor junta-as no sucesso do autosave antes de adotar data.version, e já não recarrega o mapa.
    const at = detail.indexOf('simMergeReturnedColumns(scenariosRef.current, returnedColumns)');
    assert.ok(at > 0 && at < detail.indexOf('mapVersionRef.current = data.version'));
    assert.doesNotMatch(detail, /router\.reload\(\{ only: \['bankFines', 'proposal'\] \}\)/);
});
