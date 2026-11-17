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
// ── REESCRITO DELIBERADAMENTE (LF-1423, revisão do #352) ───────────────────
//
// Este ficheiro nunca correu: estava fora da cadeia escrita à mão do
// `npm run test:js`, e ficou meses a afirmar coisas que já não eram verdade.
// Quando o #352 o trouxe de volta, cinco asserções em três testes estavam
// desactualizadas, por DUAS causas independentes:
//
//  1. o fixture tem `multirriscos: ""`. Pela regra deliberada «uma célula EM
//     BRANCO não é 0€», qualquer total que inclua os Multirriscos é SUPRIMIDO e
//     explicado por extenso. Quatro totais (mensal, anual, "Despesas recorrentes
//     (período completo)" e "Custo total da operação") são `""` e não um número;
//  2. a linha "Custos de escritura (uma vez)" foi renomeada para "Custos de
//     escritura, impostos incluídos (uma vez)" — e esta só se via DEPOIS de a
//     primeira estar resolvida, porque o ficheiro abortava antes de lá chegar.
//
// O fixture NÃO pode ser alterado: tests/Unit/CreditSimulatorServiceTest.php
// compara-o byte a byte com o output de buildScenarios(), e o motor emite `""`.
// A correcção é toda deste lado.
//
// E é uma reescrita, não um afrouxamento. Pôr `''` nas quatro asserções de
// total esvaziava a intenção do ficheiro — deixava de afirmar total nenhum, que
// é precisamente o que uma "paridade" não pode fazer. Por isso cada total
// aparece agora DUAS vezes:
//
//   • na coluna do fixture, afirmando a SUPRESSÃO e a nota que a explica (é a
//     regra do branco a funcionar, e passa a estar coberta aqui);
//   • numa cópia da coluna com `multirriscos: "0,00"`, afirmando os MESMOS
//     literais de sempre (682,43 / 8189,16 / 245674,80 / 253416,84) — que são
//     os que o teste PHP repete, e que continuam a ser o par de números cuja
//     deriva tem de partir alguma coisa.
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
    simFmtYears,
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

// A MESMA coluna do fixture com os Multirriscos preenchidos a zero. Não é um
// fixture alternativo: é o payload do motor com uma única célula completada, o
// que isola a regra do branco de tudo o resto. Serve para os totais voltarem a
// ser números e os literais da paridade continuarem afirmados.
const fixaCompleta = simScenarioFromBackend(
    (() => {
        const sc = scenarios.find((s) => s.type === 'fixa');
        return { ...sc, banks: sc.banks.map((b) => ({ ...b, multirriscos: '0,00' })) };
    })(),
    scenarios.find((s) => s.type === 'fixa').banks[0].loan_amount
);

/** O total foi suprimido, e a nota diz que é por falta dos Multirriscos. */
const assertSuprimido = (table, label) => {
    assert.strictEqual(total(table, label), '', `"${label}" tem de sair suprimido (célula em branco)`);
    assert.deepStrictEqual(table.incomplete, [{ bank: 'Estimativa L&F', missing: ['Multirriscos'] }]);
    assert.ok(
        table.incompleteNote?.includes('Estimativa L&F — falta Multirriscos'),
        `a supressão tem de ser explicada por extenso; obtido: ${table.incompleteNote}`
    );
};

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
    assert.strictEqual(cell(table, 'Duração'), '30 anos'); // LF-1819: com unidade
    assert.strictEqual(cell(table, 'Seguro de Vida'), '25,50€');
    // O motor não cota Multirriscos, e emite um branco em vez de um zero. É
    // esta célula que suprime os totais mais abaixo — fica afirmada aqui para
    // a causa estar escrita no ficheiro, e não só nos efeitos.
    assert.strictEqual(cell(table, 'Multirriscos'), '');
});

test('vista Mensal: o total do fixture é suprimido, porque os Multirriscos vêm em branco', () => {
    const table = simBuildView(byType.fixa, 'mensal');
    // O motor emite `multirriscos: ""`. Um branco não é 0€, por isso a soma não
    // é apresentada — é a regra a funcionar, não um defeito.
    assertSuprimido(table, 'Despesas Totais');
    // Os custos únicos da escritura NÃO aparecem na vista mensal.
    assert.strictEqual(cell(table, 'Impostos de escritura'), undefined);
});

test('vista Mensal: com a coluna completa, despesas recorrentes = prestação + seguros', () => {
    const table = simBuildView(fixaCompleta, 'mensal');
    // 656,93 + 25,50 + 0 = 682,43 — o mesmo literal que o teste PHP afirma.
    assert.strictEqual(total(table, 'Despesas Totais'), '682,43€');
    assert.deepStrictEqual(table.incomplete, []);
});

test('vista Anual: as recorrentes ×12, os custos únicos continuam fora', () => {
    const table = simBuildView(byType.fixa, 'anual');
    // As PARCELAS escalam sempre — é a semântica da vista, e continua afirmada
    // sobre o fixture tal como o motor o produz.
    assert.strictEqual(cell(table, 'Mensalidade'), '7883,16€'); // 656,93 × 12
    assert.strictEqual(cell(table, 'Seguro de Vida'), '306,00€'); // 25,50 × 12
    // O total, esse, herda a supressão da parcela em branco.
    assertSuprimido(table, 'Despesas Totais');
    // E com a coluna completa volta a ser o literal do teste PHP: 682,43 × 12.
    assert.strictEqual(total(simBuildView(fixaCompleta, 'anual'), 'Despesas Totais'), '8189,16€');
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

    // A linha da escritura NÃO inclui os Multirriscos, por isso é a única das
    // três que continua a ser um número sobre o fixture cru. O rótulo é o de
    // 30/08 (`90a45a5d5`, H2 do relatório FINE): "impostos incluídos" entrou
    // para a distinguir dos custos de escritura SEM impostos — a mesma palavra
    // nomeava dois totais a ~8.500€ de distância.
    assert.strictEqual(total(table, 'Custos de escritura, impostos incluídos (uma vez)'), '7742,04€');
    assert.strictEqual(
        total(table, 'Custos de escritura (uma vez)'),
        undefined,
        'o rótulo antigo não pode voltar: sem "impostos incluídos" a mesma palavra nomeia dois totais a ~8.500€ de distância'
    );

    // As duas que somam os Multirriscos herdam a supressão.
    assertSuprimido(table, 'Despesas recorrentes (período completo)');
    assertSuprimido(table, 'Custo total da operação');

    // Os custos únicos não escalam com o prazo.
    assert.strictEqual(cell(table, 'Impostos de escritura'), '6042,04€');
    // E a ressalva D2 acompanha sempre esta vista.
    assert.ok(table.caveat && table.caveat.includes('período inicial'));

    // Com a coluna completa, os dois totais voltam a ser os literais que o
    // teste PHP repete: 682,43 × 12 × 30 e + 7742,04.
    const completa = simBuildView(fixaCompleta, 'final');
    assert.strictEqual(total(completa, 'Despesas recorrentes (período completo)'), '245674,80€');
    assert.strictEqual(total(completa, 'Custo total da operação'), '253416,84€');
    assert.deepStrictEqual(completa.incomplete, []);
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

test('LF-1819: a Duração leva a unidade (ano/anos, vírgula decimal)', () => {
    assert.strictEqual(simFmtYears(1), '1 ano');
    assert.strictEqual(simFmtYears(40), '40 anos');
    assert.strictEqual(simFmtYears('25.5'), '25,5 anos');
});

console.log(`\n${passed} testes JS passaram (simulationMap.js × fixture do motor PHP).`);
