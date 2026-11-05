// LF-1612 — «250.000» era lido como 250: o ponto único contava como decimal.
// Em pt-PT o ponto agrupa milhares e a vírgula é o decimal.
//
// Correr: `node tests/js/moneyString.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, resolve } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const { normalizeMoneyString: n } = await import(
    pathToFileURL(resolve(here, '..', '..', 'resources/js/lib/moneyString.js')).href
);

test('ponto de milhares: 4, 6 e 7 dígitos', () => {
    assert.strictEqual(n('1.234'), '1234'); // 4 dígitos
    assert.strictEqual(n('250.000'), '250000'); // 6 dígitos
    assert.strictEqual(n('999.999'), '999999');
    assert.strictEqual(n('1.234.567'), '1234567'); // 7 dígitos
    assert.strictEqual(n('12.345.678.901'), '12345678901');
});

test('milhares + vírgula decimal', () => {
    assert.strictEqual(n('250.000,00'), '250000.00');
    assert.strictEqual(n('250.000,50'), '250000.50');
    assert.strictEqual(n('1.234,56'), '1234.56');
    assert.strictEqual(n('1.234.567,8'), '1234567.8');
});

test('sem separadores e vírgula simples', () => {
    assert.strictEqual(n('250000'), '250000');
    assert.strictEqual(n('1234'), '1234');
    assert.strictEqual(n('12,5'), '12.5');
    assert.strictEqual(n('1234,56'), '1234.56');
    assert.strictEqual(n('0,5'), '0.5');
    assert.strictEqual(n('12,345'), '12.345'); // vírgula é sempre decimal
});

test('espaços de milhares (normal, NBSP, NNBSP)', () => {
    assert.strictEqual(n('1 234,56'), '1234.56');
    assert.strictEqual(n('1 234,56'), '1234.56');
    assert.strictEqual(n('1 234,56'), '1234.56');
    assert.strictEqual(n('250 000'), '250000');
});

test('ponto único ambíguo: decimal só quando não pode ser um grupo de milhares', () => {
    assert.strictEqual(n('12.5'), '12.5');
    assert.strictEqual(n('1.2'), '1.2');
    assert.strictEqual(n('1.23'), '1.23');
    assert.strictEqual(n('1234.56'), '1234.56');
    assert.strictEqual(n('0.500'), '0.500'); // grupo de milhares nunca começa por 0
    assert.strictEqual(n('1234.567'), '1234.567'); // 4 dígitos antes: não é grupo
});

test('digitar «1.234.567» tecla a tecla: o valor final é o certo', () => {
    assert.strictEqual(n('1.234.567'), '1234567');
    assert.strictEqual(n('1.'), '1');
    assert.strictEqual(n('1.234.'), '1234');
});

test('vazio e lixo', () => {
    assert.strictEqual(n(''), '');
    assert.strictEqual(n(null), '');
    assert.strictEqual(n('   '), '');
    assert.strictEqual(n('€'), '');
    assert.strictEqual(n(','), '');
});
