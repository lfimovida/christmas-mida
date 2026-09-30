// LF-100430 — formatarCurrency (ecrãs de comissões e PDF de comissões) agrupa
// SEMPRE os milhares, como o formatEuros e o number_format do PHP.
//
//   npm run test:js
//
// O Intl pt-PT tem minimumGroupingDigits: 2, por isso não agrupa números de 4
// dígitos: «1250,00 €» ao lado de «125 000,00 €». É por isso que cada caso
// testa um valor de 4 dígitos E um de 6 — só o de 6 passa com o defeito.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formatarCurrency } from '../../resources/js/lib/format-currency.js';
import { formatEuros } from '../../resources/js/lib/realEstateProcess.js';

const NB = '\u00a0';

test('agrupa os milhares de 4 dígitos, e também os de 6', () => {
    // Âncora: o de 6 dígitos já agrupava antes; o de 4 é o defeito.
    assert.equal(formatarCurrency(125000), `125${NB}000,00${NB}€`);
    assert.equal(formatarCurrency(1250), `1${NB}250,00${NB}€`);
    assert.equal(formatarCurrency(1234.56), `1${NB}234,56${NB}€`);
    assert.equal(formatarCurrency(1234567.8), `1${NB}234${NB}567,80${NB}€`);
});

test('valores pequenos e zero', () => {
    assert.equal(formatarCurrency(0), `0,00${NB}€`);
    assert.equal(formatarCurrency(999.5), `999,50${NB}€`);
    assert.equal(formatarCurrency(0.005), `0,01${NB}€`);
});

test('arredonda como o servidor (number_format): metade para cima sobre o decimal', () => {
    // Âncora: um valor que não depende do arredondamento.
    assert.equal(formatarCurrency(1.25), `1,25${NB}€`);
    // O toFixed(2) sozinho arredonda o binário exato e dava 1,00 / 2,67 / 0,36
    // — um cêntimo abaixo do PHP e do Intl de antes (revisão do #483).
    assert.equal(formatarCurrency(1.005), `1,01${NB}€`);
    assert.equal(formatarCurrency(2.675), `2,68${NB}€`);
    assert.equal(formatarCurrency(7.3 * 0.05), `0,37${NB}€`); // um produto API × taxa, como o PDF calcula
    assert.equal(formatarCurrency(1234.565), `1${NB}234,57${NB}€`);
    assert.equal(formatarCurrency(-1.005), `-1,01${NB}€`);
    // Um negativo que arredonda para zero não leva sinal.
    assert.equal(formatarCurrency(-0.004), `0,00${NB}€`);
});

test('negativos: hífen «-», agrupado (o PDF usa a Helvetica WinAnsi, sem U+2212)', () => {
    assert.equal(formatarCurrency(-1500), `-1${NB}500,00${NB}€`);
    assert.equal(formatarCurrency(-125000.5), `-125${NB}000,50${NB}€`);
    assert.equal(formatarCurrency(-12.3), `-12,30${NB}€`);
    // -0 não é uma devolução: sem sinal.
    assert.equal(formatarCurrency(-0), `0,00${NB}€`);
    assert.ok(!formatarCurrency(-1500).includes('\u2212'), 'o U+2212 não aparece no PDF');
});

test('strings numéricas (coluna decimal sem cast) são formatadas, não passam intactas', () => {
    assert.equal(formatarCurrency('1250.0000'), `1${NB}250,00${NB}€`);
    assert.equal(formatarCurrency('125000.00'), `125${NB}000,00${NB}€`);
    assert.equal(formatarCurrency('-37.5'), `-37,50${NB}€`);
});

test('null, undefined, vazio e não-números dão «—» em vez de rebentar a página', () => {
    // Âncora: um número a sério sai formatado — o «—» abaixo não é o
    // formatador a devolver sempre o mesmo.
    assert.equal(formatarCurrency(5), `5,00${NB}€`);
    for (const v of [null, undefined, '', 'abc', NaN, Infinity]) {
        assert.equal(formatarCurrency(v), '—', `valor ${String(v)}`);
    }
});

test('é o formatEuros, tirando o sinal dos negativos', () => {
    for (const v of [0, 7, 1250, 99999.99, 125000, '1250.0000', null]) {
        assert.equal(formatarCurrency(v), formatEuros(v), `valor ${String(v)}`);
    }
    assert.equal(formatarCurrency(-1250), formatEuros(-1250).replace('\u2212', '-'));
});
