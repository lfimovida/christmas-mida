// LF-264 (M-3) — paridade REAL entre o motor PHP e a biblioteca partilhada.
//
// O "teste de paridade" original reimplementava a semântica de simulationMap.js
// em PHP e comparava-a consigo própria: nada executava o JS, por isso uma
// deriva entre os dois lados não partia nada. Este teste corre a biblioteca de
// verdade sobre o MESMO fixture que tests/Unit/CreditSimulatorServiceTest.php
// afirma ser o payload do motor:
//
//   PHP  — buildScenarios(...) === tests/fixtures/credit_simulator_scenarios.json
//   JS   — simScenarioFromBackend + simBuildView sobre esse ficheiro === estes números
//
// Mexer no formato/valores do payload parte o teste PHP; mexer na semântica das
// vistas (×12, ×12×duração, custos únicos só uma vez) parte este. Os totais
// literais abaixo são os mesmos que o teste PHP repete, de propósito.
//
// Correr: `node tests/js/simulationMap.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import {
    simScenarioFromBackend,
    simBuildView,
    simScenarioLabels,
} from '../../resources/js/lib/simulationMap.js';

const here = dirname(fileURLToPath(import.meta.url));
const scenarios = JSON.parse(
    readFileSync(join(here, '../fixtures/credit_simulator_scenarios.json'), 'utf8')
);

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

// Exatamente como SimulationResults.jsx mapeia os cenários do backend.
const mapped = scenarios.map((sc) => simScenarioFromBackend(sc, sc.banks?.[0]?.loan_amount || ''));
const byType = Object.fromEntries(scenarios.map((sc, i) => [sc.type, mapped[i]]));

const cell = (table, label) => table.expenseRows.find((r) => r.label.startsWith(label))?.values[0];
const total = (table, label) => table.totalRows.find((r) => r.label === label)?.values[0];

test('o fixture tem os quatro cenários de taxa, na ordem do motor', () => {
    assert.deepStrictEqual(
        scenarios.map((s) => s.type),
        ['variavel_6m', 'variavel_12m', 'mista', 'fixa']
    );
    assert.deepStrictEqual(simScenarioLabels(mapped), [
        'Taxa variável 6 meses',
        'Taxa variável 12 meses',
        'Taxa mista',
        'Taxa fixa',
    ]);
});

test('as células do payload chegam todas à coluna (nada fica vazio em silêncio)', () => {
    const table = simBuildView(byType.fixa, 'mensal');
    assert.strictEqual(cell(table, 'Valor de Aquisição'), '200000,00€');
    assert.strictEqual(cell(table, 'Valor do empréstimo'), '150000,00€');
    assert.strictEqual(cell(table, 'Mensalidade'), '656,93€');
    assert.strictEqual(cell(table, 'Duração'), '30');
    assert.strictEqual(cell(table, 'Seguro de Vida'), '25,50€');
});

test('vista Mensal: despesas recorrentes = prestação + seguros', () => {
    const table = simBuildView(byType.fixa, 'mensal');
    // 656,93 + 25,50 = 682,43 — o mesmo literal que o teste PHP afirma.
    assert.strictEqual(total(table, 'Despesas Totais'), '682,43€');
    // Os custos únicos da escritura NÃO aparecem na vista mensal.
    assert.strictEqual(cell(table, 'Impostos de escritura'), undefined);
});

test('vista Anual: as recorrentes ×12, os custos únicos continuam fora', () => {
    const table = simBuildView(byType.fixa, 'anual');
    assert.strictEqual(total(table, 'Despesas Totais'), '8189,16€');
    assert.strictEqual(cell(table, 'Mensalidade'), '7883,16€'); // 656,93 × 12
    assert.strictEqual(cell(table, 'Seguro de Vida'), '306,00€'); // 25,50 × 12
});

test('vista 1º Mês: só os custos de escritura (IMT/Selo + contratuais + DPA)', () => {
    const table = simBuildView(byType.fixa, 'primeiroMes');
    assert.strictEqual(cell(table, 'Custos Contratuais'), '1000,00€');
    assert.strictEqual(cell(table, 'DPA'), '700,00€');
    assert.strictEqual(cell(table, 'Impostos de escritura'), '6042,04€');
    // 1000 + 700 + 6042,04 — o mesmo literal que o teste PHP afirma.
    assert.strictEqual(total(table, 'Despesas Totais'), '7742,04€');
    // A prestação não é paga no mês da escritura.
    assert.strictEqual(cell(table, 'Mensalidade'), undefined);
});

test('vista Até-ao-fim: recorrentes ×12×duração + escritura uma só vez', () => {
    const table = simBuildView(byType.fixa, 'final');
    assert.strictEqual(total(table, 'Despesas recorrentes (período completo)'), '245674,80€');
    assert.strictEqual(total(table, 'Custos de escritura (uma vez)'), '7742,04€');
    // 682,43 × 12 × 30 + 7742,04 — o mesmo literal que o teste PHP afirma.
    assert.strictEqual(total(table, 'Custo total da operação'), '253416,84€');
    // Os custos únicos não escalam com o prazo.
    assert.strictEqual(cell(table, 'Impostos de escritura'), '6042,04€');
    // E a ressalva D2 acompanha sempre esta vista.
    assert.ok(table.caveat && table.caveat.includes('período inicial'));
});

test('as linhas de taxa transportam o par (spread, TAN) de cada cenário', () => {
    const variavel = simBuildView(byType.variavel_6m, 'mensal');
    assert.deepStrictEqual(
        variavel.rateRows.map((r) => [r.label, r.values[0]]),
        [
            ['Spread', '0,90%'],
            ['TAN', '3,65%'],
            [
                'Estrutura da taxa',
                'Euribor 6M (2,75%) + spread 0,90% — a prestação é revista a cada 6 meses conforme a Euribor em vigor.',
            ],
        ]
    );

    // Taxa fixa: sem spread — a linha desaparece em vez de mostrar "-".
    const fixa = simBuildView(byType.fixa, 'mensal');
    assert.deepStrictEqual(
        fixa.rateRows.map((r) => r.label),
        ['TAN', 'Estrutura da taxa']
    );
    assert.strictEqual(fixa.rateRows[0].values[0], '3,30%');
});

test('cada cenário tem a SUA prestação (as quatro TAN são diferentes)', () => {
    const prestacoes = ['variavel_6m', 'variavel_12m', 'mista', 'fixa'].map(
        (t) => cell(simBuildView(byType[t], 'mensal'), 'Mensalidade')
    );
    assert.deepStrictEqual(prestacoes, ['686,19€', '703,21€', '640,52€', '656,93€']);
    assert.strictEqual(new Set(prestacoes).size, 4);
});

console.log(`\n${passed} testes JS passaram (simulationMap.js × fixture do motor PHP).`);
