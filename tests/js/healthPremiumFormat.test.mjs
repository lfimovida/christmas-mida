// LF-100328 — o prémio do cabeçalho dos cartões de saúde escreve-se como os
// capitais da mesma página: ponto nos milhares, vírgula e sempre cêntimos.
//
// O `Intl.NumberFormat('pt-PT')` que lá estava tem `minimumGroupingDigits: 2`:
// «1205,34» (quatro casas não agrupam) e, a partir de cinco, agrupa com espaço
// («1 028 806,58»). Por isso os valores de teste têm 4 E 7 dígitos: um valor
// de 5-6 dígitos não distinguia o defeito do agrupamento a espaço.
//
//   node --test tests/js/healthPremiumFormat.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { formatHealthPremium, formatHealthCapital } from '../../resources/js/lib/healthCoverageCatalog.js';

test('4 dígitos: agrupa com ponto (o Total anual de um tomador de 31 anos)', () => {
    assert.equal(formatHealthPremium(1205.34), '1.205,34 €');
});

test('7 dígitos: pontos, não espaços', () => {
    assert.equal(formatHealthPremium(1028806.58), '1.028.806,58 €');
});

test('meio cêntimo arredonda para cima, como o Intl que lá estava (38,105 → 38,11)', () => {
    // (403,90 + 29,11 + 24,25) / 12: em binário é 38,10499…, e o toFixed(2) dava 38,10.
    const mensal = (403.9 + 29.11 + 24.25) / 12;
    assert.equal(mensal.toFixed(2), '38.10', 'premissa: o valor é mesmo o caso do binário abaixo de meio');
    assert.equal(formatHealthPremium(mensal), '38,11 €');
});

test('cêntimos sempre, mesmo redondos e abaixo de mil', () => {
    assert.equal(formatHealthPremium(12.5), '12,50 €');
    assert.equal(formatHealthPremium(100), '100,00 €');
});

test('sem valor: 0,00 € (o que o cabeçalho mostrava antes)', () => {
    assert.equal(formatHealthPremium(undefined), '0,00 €');
    assert.equal(formatHealthPremium(0), '0,00 €');
});

test('o capital das coberturas continua sem ,00 (controlo: a partilha não o mudou)', () => {
    assert.equal(formatHealthCapital(2000), '2.000 €');
    assert.equal(formatHealthCapital(1500.5), '1.500,50 €');
});
