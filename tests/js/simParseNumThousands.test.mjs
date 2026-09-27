// Três parsers de números PT, um deliberadamente diferente.
//
//   simParseNum("1.500")                     → era 1.5
//   FineFieldMapper::parseNumber("1.500")    → 1.5
//   FineReportWriter::escrituraCell("1.500") → 1500.0
//
// Uma célula "1.500" escrita à mão valia 1.500,00€ no email e 1,50€ na página
// do cliente. Todas as colunas de dinheiro do mapa são TEXTO na base de dados
// (create_funding_simulation_maps_table), por isso não há precisão numérica em
// lado nenhum: a correção assenta inteiramente em os parsers coincidirem.
//
// Correr: `node tests/js/simParseNumThousands.test.mjs`.
import assert from 'node:assert';
import { simParseNum, simFmtMoney } from '../../resources/js/lib/simulationMap.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('um agrupamento de milhares só com pontos é lido como milhares', () => {
    assert.strictEqual(simParseNum('1.500'), 1500);
    assert.strictEqual(simParseNum('1.500€'), 1500);
    assert.strictEqual(simParseNum('150.000'), 150000);
    assert.strictEqual(simParseNum('1.234.567'), 1234567);
    assert.strictEqual(simFmtMoney(simParseNum('1.500')), '1500,00€');
});

test('um decimal continua a ser um decimal', () => {
    // Um só dígito depois do ponto não é um grupo de milhares.
    assert.strictEqual(simParseNum('1.5'), 1.5);
    assert.strictEqual(simParseNum('3,5'), 3.5);
    assert.strictEqual(simParseNum('0,75'), 0.75);
    // Quatro dígitos também não.
    assert.strictEqual(simParseNum('1.5000'), 1.5);
});

test('o formato PT completo não muda', () => {
    assert.strictEqual(simParseNum('1.234,56 €'), 1234.56);
    assert.strictEqual(simParseNum('150.000,00€'), 150000);
    assert.strictEqual(simParseNum('350,00€'), 350);
    assert.strictEqual(simParseNum('30'), 30);
    assert.strictEqual(simParseNum(''), 0);
    assert.strictEqual(simParseNum(null), 0);
});

console.log(`\n${passed} testes OK`);
