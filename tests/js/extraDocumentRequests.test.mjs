// LF-1101 — os títulos que o cartão «Outros documentos» envia ao servidor.
//
// Correr: `node tests/js/extraDocumentRequests.test.mjs`.
import assert from 'node:assert';
import { extraTitlesToSend } from '../../resources/js/lib/extraDocumentRequests.js';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('sem vazios e sem espaços a mais', () => {
    assert.deepStrictEqual(extraTitlesToSend(['', '   ', '  CV  ', 'Relatório   de  contas']), ['CV', 'Relatório de contas']);
});

test('sem repetidos, ignorando maiúsculas', () => {
    assert.deepStrictEqual(extraTitlesToSend(['CV', 'cv', 'Cv ']), ['CV']);
});

test('cortados ao limite do servidor', () => {
    assert.strictEqual(extraTitlesToSend(['a'.repeat(200)], 120)[0].length, 120);
});

test('nada para enviar = lista vazia (o botão fica desligado)', () => {
    assert.deepStrictEqual(extraTitlesToSend(['']), []);
    assert.deepStrictEqual(extraTitlesToSend(undefined), []);
});

console.log(`\n${passed} testes OK`);
