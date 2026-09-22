// A Mida só navega para destinos LOCAIS: um `url` que aponte para fora (ou um
// `javascript:`) tem de sair como `null`, nunca como destino.
//
// Este ficheiro asseria desde sempre, mas não IMPRIMIA nada por asserção — só
// uma frase no fim. Para o corredor (tests/js/run.mjs) isso é indistinguível de
// um ficheiro que não executa nada: zero linhas `ok`, saída 0, verde. Foi o
// primeiro ficheiro apanhado pelo piso por ficheiro que o corredor passou a ter
// (seguimento do #352); passa a declarar o que verifica, em vez de o guardar
// para si.
//
// Correr: `node tests/js/midaNavigation.test.mjs`.
import assert from 'node:assert/strict';
import { navigationUrl } from '../../resources/js/Components/Mida/navigation.js';

const origin = 'https://lf.example';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

test('um destino local passa tal e qual, com query string incluída', () => {
    assert.equal(navigationUrl({ url: '/comissoes?month=9&year=2026' }, origin), '/comissoes?month=9&year=2026');
});

for (const url of ['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '/\nevil.example']) {
    test(`recusa ${JSON.stringify(url)}`, () => {
        assert.equal(navigationUrl({ url }, origin), null);
    });
}

test('sem destino nenhum não se navega', () => {
    assert.equal(navigationUrl(null, origin), null);
});

console.log(`\n${passed} testes OK (Mida navigation: destinos locais aceites, URLs inseguros recusados).`);
