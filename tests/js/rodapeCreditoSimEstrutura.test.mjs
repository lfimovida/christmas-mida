// LF-100484 — (1) todas as páginas públicas do processo de crédito usam o rodapé
// partilhado com a entidade de CRÉDITO (config/credit_intermediary.php) e
// nenhuma escreve a outra entidade à mão; (2) singular/plural de «falta/faltam»;
// (3) editar o spread atualiza o texto «Estrutura da taxa».
//
// Correr: `node tests/js/rodapeCreditoSimEstrutura.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { simSyncRateStructure } from '../../resources/js/lib/simulationMap.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }
const read = (p) => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8');

const CREDIT_PAGES = [
    'RgpdConsent', 'DocumentsRequest', 'BankChoice', 'ClientEmailReply',
    'SimularCredito', 'SimularCreditoResultados', 'SimuladorIndisponivel',
];

for (const page of CREDIT_PAGES) {
    test(`${page}: rodapé partilhado, variante credit`, () => {
        const src = read(`Pages/Public/${page}.jsx`);
        assert.match(src, /import GuestFooter from "@\/Components\/Guest\/GuestFooter"/);
        const uses = src.match(/<GuestFooter[^>]*>/g) || [];
        assert.strictEqual(uses.length, 1, 'um só rodapé');
        assert.match(uses[0], /variant="credit"/);
    });
    test(`${page}: não escreve a entidade de seguros`, () => {
        const src = read(`Pages/Public/${page}.jsx`);
        assert.doesNotMatch(src, /GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL|515326720/i);
    });
}

test('o rodapé de crédito lê a entidade do config partilhado, sem texto à mão', () => {
    const src = read('Components/Guest/GuestFooter.jsx');
    assert.match(src, /isCredit\s*\? ci\?\.entity/);
    assert.match(src, /usePage\(\)\.props\.creditIntermediary/);
});

test('«falta/faltam» concorda com o número nas páginas do cliente', () => {
    const src = read('Pages/Public/DocumentsRequest.jsx');
    assert.doesNotMatch(src, /Ainda faltam[^\n]*missingSlots > 1/);
    // LF-1814: os textos passaram para o dicionário, com _one / _other escolhidos
    // por `count` (core.js). A página passa o número; o dicionário concorda.
    assert.strictEqual((src.match(/\{ count: missingSlots \}/g) || []).length, 2);
    const dict = read('i18n/documentsRequest.js');
    for (const k of ['submit.missing', 'confirm.title']) {
        assert.match(dict, new RegExp(`"${k.replace('.', '\\.')}_one": "[^"]*\\bfalta\\b`));
        assert.match(dict, new RegExp(`"${k.replace('.', '\\.')}_other": "[^"]*\\bfaltam\\b`));
    }
    const staff = read('Components/ProcessManagement/PropertyDocsCard.jsx');
    assert.match(staff, /missing\.length === 1 \? 'falta' : 'faltam'/);
});

test('spread editado atualiza «spread N%» na estrutura, em pt-PT com 2 decimais', () => {
    assert.strictEqual(
        simSyncRateStructure('Euribor a 12 meses + spread 1,10%', '1,10%', '0,95%'),
        'Euribor a 12 meses + spread 0,95%');
    assert.strictEqual(
        simSyncRateStructure('Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,9%', '0,9%', '0,85'),
        'Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,85%');
    assert.strictEqual(simSyncRateStructure('Euribor + spread 1,00%', '1.00', '1.25'), 'Euribor + spread 1,25%');
    assert.strictEqual(simSyncRateStructure('Euribor 6M + 1,5%', '1,5%', '1,8'), 'Euribor 6M + 1,80%');
});
test('forma «+ N%» (a placeholder do editor): só o número do spread muda', () => {
    assert.strictEqual(
        simSyncRateStructure('Fixa 2 anos a 1%, depois Euribor 6M + 1,5%', '1,5%', '1,8'),
        'Fixa 2 anos a 1%, depois Euribor 6M + 1,80%');
    assert.strictEqual(
        simSyncRateStructure('Fixa 24 meses a 0,9%, depois Euribor + 0,9%', '0,9%', '0,8%'),
        'Fixa 24 meses a 0,9%, depois Euribor + 0,80%');
});
test('apagar o campo por inteiro e escrever: o texto só muda ao sair, com o valor de entrada', () => {
    // O editor chama a função uma vez, no blur: entrada «1,5%», saída «1,8».
    const text = 'Fixa 2 anos a 1%, depois Euribor 6M + 1,5%';
    assert.strictEqual(simSyncRateStructure(text, '1,5%', '1,8'), 'Fixa 2 anos a 1%, depois Euribor 6M + 1,80%');
    // Valores intermédios (nunca devem chegar aqui) não corrompem: o antigo não aparece.
    assert.strictEqual(simSyncRateStructure(text, '1,5%', ''), text);
    assert.strictEqual(simSyncRateStructure(text, '', '1,8'), text);
    // Sem alteração líquida, nada muda.
    assert.strictEqual(simSyncRateStructure(text, '1,5%', '1,5'), text);
});
test('valor antigo ausente ou ambíguo: o texto fica intacto', () => {
    assert.strictEqual(simSyncRateStructure('Taxa fixa 3,00% durante todo o prazo', '1,5%', '1,8'), 'Taxa fixa 3,00% durante todo o prazo');
    assert.strictEqual(simSyncRateStructure('Fixa a 1,5%, depois Euribor + 0,9%', '1,5%', '1,8'), 'Fixa a 1,5%, depois Euribor + 0,9%');
    assert.strictEqual(simSyncRateStructure('Euribor + 0,9% (spread 0,9%)', '0,9%', '0,8'), 'Euribor + 0,9% (spread 0,9%)');
    assert.strictEqual(simSyncRateStructure('', '1%', '2%'), '');
});
test('o editor liga a sincronização ao campo do spread', () => {
    const src = read('Pages/ProcessManagement/Detail.jsx');
    assert.match(src, /rate\.key === 'spread' && s\.rates\.estruturaTaxa/);
    assert.match(src, /simSyncRateStructure\(s\.rates\.estruturaTaxa\[bankIndex\], onFocusValue/);
    assert.match(src, /onFocus=\{rate\.key === 'spread'/);
    // nunca por tecla: o onChange só grava o valor digitado
    assert.match(src, /onChange=\{\(e\) => setActive\(s => \{ s\.rates\[rate\.key\]\[bankIndex\] = e\.target\.value; \}\)\}/);
});

console.log(`${passed} ok`);
