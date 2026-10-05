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
    assert.match(src, /isCredit\s*\? ci\.entity/);
    assert.match(src, /usePage\(\)\.props\.creditIntermediary/);
});

test('«falta/faltam» concorda com o número nas páginas do cliente', () => {
    const src = read('Pages/Public/DocumentsRequest.jsx');
    assert.doesNotMatch(src, /Ainda faltam[^\n]*missingSlots > 1/);
    assert.strictEqual((src.match(/missingSlots === 1 \? 'falta' : 'faltam'/g) || []).length, 2);
    const staff = read('Components/ProcessManagement/PropertyDocsCard.jsx');
    assert.match(staff, /missing\.length === 1 \? 'falta' : 'faltam'/);
});

test('spread editado atualiza «spread N%» na estrutura', () => {
    assert.strictEqual(
        simSyncRateStructure('Euribor a 12 meses + spread 1,10%', '1,10%', '0,95%'),
        'Euribor a 12 meses + spread 0,95%');
    assert.strictEqual(
        simSyncRateStructure('Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,9%', '0,9%', '0,85'),
        'Fixa 24 meses a 3,1%, depois Euribor a 6 meses + spread 0,85%');
});
test('escrita a meio («0,») não parte o texto e o valor final fica certo', () => {
    let text = 'Euribor 6M + spread 1,10%';
    let prev = '1,10%';
    for (const typed of ['1,1', '1,', '1', '0', '0,', '0,9']) {
        text = simSyncRateStructure(text, prev, typed);
        prev = typed;
    }
    assert.strictEqual(text, 'Euribor 6M + spread 0,9%');
});
test('sem a palavra spread, troca o valor antigo só se for inequívoco', () => {
    assert.strictEqual(simSyncRateStructure('Euribor 6M + 0,9%', '0,9%', '0,8%'), 'Euribor 6M + 0,8%');
    assert.strictEqual(simSyncRateStructure('Fixa 24 meses a 0,9%, depois Euribor + 0,9%', '0,9%', '0,8%'),
        'Fixa 24 meses a 0,9%, depois Euribor + 0,9%');
});
test('spread apagado ou texto vazio: não mexe', () => {
    assert.strictEqual(simSyncRateStructure('Euribor + spread 1%', '1%', ''), 'Euribor + spread 1%');
    assert.strictEqual(simSyncRateStructure('', '1%', '2%'), '');
});
test('o editor liga a sincronização ao campo do spread', () => {
    const src = read('Pages/ProcessManagement/Detail.jsx');
    assert.match(src, /rate\.key === 'spread' && s\.rates\.estruturaTaxa/);
    assert.match(src, /simSyncRateStructure\(s\.rates\.estruturaTaxa\[bankIndex\]/);
});

console.log(`${passed} ok`);
