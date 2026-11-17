// LF-1109 — a coluna que o Mapa de Simulações da GC destaca como a escolha do
// cliente. A regra vive na biblioteca partilhada para ser testável: o cenário
// escolhido manda (um separador que o cliente nunca viu não pode aparecer como
// «Escolha do cliente»), um cenário não resolvido não destaca nada, e o nome
// exato ganha ao canónico.
//
// Correr: `node --test tests/js/simChosenBankColumn.test.mjs`.
import assert from 'node:assert';
import test from 'node:test';
import { simChosenBankColumn, simFingerprintMatches, simScenarioFingerprint, simScenarioFromBackend } from '../../resources/js/lib/simulationMap.js';

const scenario = (...banks) => ({ banks });
const choice = (overrides = {}) => ({
    selected_bank_name: 'CGD',
    selected_at: '11-09-2026 14:30',
    selected_scenario_index: 0,
    selected_scenario_fingerprint: null,
    scenario_unresolved: false,
    ...overrides,
});

test('the fingerprint mirrors SimulationMapService::scenarioFingerprint', () => {
    assert.strictEqual(simScenarioFingerprint({ type: 'fixa', name: 'Cenário 1' }), 'type:fixa');
    assert.strictEqual(simScenarioFingerprint({ type: null, name: ' Multiopções ' }), 'name:Multiopções');
    assert.strictEqual(simScenarioFingerprint({}), 'name:');
});

test('the chosen tab must still hold the chosen scenario', () => {
    const fixa = { type: 'fixa', name: '', banks: ['BPI', 'CGD'] };
    const mista = { type: 'mista', name: '', banks: ['BPI', 'CGD'] };
    const picked = choice({ selected_scenario_fingerprint: 'type:fixa' });
    assert.strictEqual(simChosenBankColumn(fixa, 0, picked), 1);
    // The GC deleted a tab above: "Taxa mista" now sits at the chosen position
    // on this page, before live-sync brings the resolved prop.
    assert.strictEqual(simChosenBankColumn(mista, 0, picked), -1);
});

test('highlights the chosen bank on the chosen scenario', () => {
    assert.strictEqual(simChosenBankColumn(scenario('BPI', 'CGD', 'UCI'), 0, choice()), 1);
});

test('does not highlight the same bank on another scenario tab', () => {
    assert.strictEqual(simChosenBankColumn(scenario('BPI', 'CGD', 'UCI'), 1, choice()), -1);
});

test('does not highlight anything when the chosen scenario no longer resolves', () => {
    assert.strictEqual(simChosenBankColumn(scenario('CGD'), 0, choice({ selected_scenario_index: null, scenario_unresolved: true })), -1);
});

test('a choice recorded without a scenario still highlights by name on any tab', () => {
    const legacy = choice({ selected_scenario_index: null });
    assert.strictEqual(simChosenBankColumn(scenario('BPI', 'CGD'), 0, legacy), 1);
    assert.strictEqual(simChosenBankColumn(scenario('CGD', 'BPI'), 3, legacy), 0);
});

test('no choice, no highlight', () => {
    assert.strictEqual(simChosenBankColumn(scenario('CGD'), 0, { selected_bank_name: null }), -1);
    assert.strictEqual(simChosenBankColumn(scenario('CGD'), 0, null), -1);
});

test('the exact column wins over another column of the same bank', () => {
    const map = scenario('CGD/125.000', 'CGD/160.000');
    assert.strictEqual(simChosenBankColumn(map, 0, choice({ selected_bank_name: 'CGD/160.000' })), 1);
});

test('a column renamed to an alias of the chosen bank is still found', () => {
    assert.strictEqual(simChosenBankColumn(scenario('BPI', 'Caixa Geral de Depósitos'), 0, choice()), 1);
});

test('the current-loan column never answers for the chosen bank', () => {
    assert.strictEqual(simChosenBankColumn(scenario('BCP ATUAL', 'BPI'), 0, choice({ selected_bank_name: 'BCP' })), -1);
});

// LF-100522 — o servidor guarda `name#sha256` para um cenário sem tipo; o
// navegador não o recalcula, usa a impressão que o servidor mandou no cenário.
const HASH = 'name#' + 'a'.repeat(64);
const untyped = () => ({ ...simScenarioFromBackend({ name: 'Opção B', type: null, banks: [{ bank_name: 'BPI' }, { bank_name: 'CGD' }], fingerprint: HASH }, '') });

test('an untyped scenario is highlighted for the new hashed fingerprint', () => {
    const sc = untyped();
    assert.strictEqual(simChosenBankColumn(sc, 0, choice({ selected_scenario_fingerprint: HASH })), 1);
});

test('an untyped scenario is still highlighted for the legacy name: fingerprint', () => {
    const sc = untyped();
    assert.strictEqual(simChosenBankColumn(sc, 0, choice({ selected_scenario_fingerprint: 'name:Opção B' })), 1);
    assert.strictEqual(simFingerprintMatches('name:Outra', sc), false);
});

test('a different untyped scenario at the same index is not highlighted', () => {
    const sc = untyped();
    assert.strictEqual(simChosenBankColumn(sc, 0, choice({ selected_scenario_fingerprint: 'name#' + 'b'.repeat(64) })), -1);
});

test('the LF-1467 key suffix is part of the typed fingerprint', () => {
    assert.strictEqual(simScenarioFingerprint({ type: 'fixa', key: 'x1' }), 'type:fixa#x1');
    const second = { type: 'fixa', key: 'x1', banks: ['CGD'] };
    assert.strictEqual(simChosenBankColumn(second, 0, choice({ selected_scenario_fingerprint: 'type:fixa' })), -1);
    assert.strictEqual(simChosenBankColumn(second, 0, choice({ selected_scenario_fingerprint: 'type:fixa#x1' })), 0);
});
