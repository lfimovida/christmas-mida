// LF-100386 — completing the CPCV's «[a preencher]» on the card.
//
// 1. The lines the process cannot know become fields on the CPCV card (for who
//    can manage it); read-only viewers see the value or «[a preencher]».
// 2. The counter reads what is left; at zero the card says the draft is
//    complete and ready for Francisco to validate.
// 3. «Sinal» and «Prazo para a escritura» say how to settle them while missing.
// 4. The print page closes with the place and date, and says nothing is left.
//
// Run: `node tests/js/cpcvParticulars.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
let failed = 0;
function test(name, fn) {
    try {
        fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n').slice(0, 4).join('\n         '));
    }
}

const CpcvCard = await loadPage('../Components/RealEstateProcesses/CpcvCard.jsx');
const CpcvPrint = await loadPage('RealEstateProcesses/CpcvPrint.jsx');

const constants = { stages: ['Anúncio do Imóvel', 'Propostas Recebidas', 'CPCV'] };
const line = (label, value, missing = false, field = null, input = null) => ({ label, value, missing, field, input: field ? (input ?? (missing ? '' : value)) : null });

const sections = ({ complete }) => [
    { key: 'seller', title: 'Primeiro outorgante — promitente-vendedor', lines: [
        line('Nome', 'Maria Proprietária'),
        complete ? line('Morada', 'Rua Direita, 10', false, 'seller_address') : line('Morada', '[a preencher]', true, 'seller_address'),
    ] },
    { key: 'price', title: 'Preço', lines: [
        line('Preço acordado', '230 000,00 €'),
        complete ? line('Sinal e forma de pagamento', 'ver Cláusula 1.ª') : line('Sinal e forma de pagamento', '[a definir nas cláusulas]', true),
    ] },
    { key: 'signing', title: 'Local e data', lines: [
        complete ? line('Local', 'Vila Real', false, 'signing_place') : line('Local', '[a preencher]', true, 'signing_place'),
        complete ? line('Data', '15 de outubro de 2026', false, 'signing_date', '2026-10-15') : line('Data', '[a preencher]', true, 'signing_date'),
    ] },
];

const proc = (complete) => ({
    id: 7, stage: 'CPCV',
    cpcv: {
        clauses: [], deal: null, signed: null, generated: sections({ complete }),
        particular_placeholders: { seller_address: 'Ex.: Rua Direita, 10, 5000-000 Vila Real', signing_place: 'Ex.: Vila Real' },
    },
});
const cardHtml = (complete, canManage = true) => renderPage(CpcvCard, { process: proc(complete), constants, canManage });

// ------------------------------------------------ 1. fields on the card
test('quem gere o CPCV vê campos nas linhas a completar, com o exemplo lá dentro', () => {
    const html = cardHtml(false);
    // Addresses run long: a text box that wraps, with the example inside.
    assert.ok(/<textarea[^>]*id="cpcv-seller_address"[^>]*placeholder="Ex.: Rua Direita, 10, 5000-000 Vila Real"/.test(html), html.slice(0, 800));
    assert.ok(/<input[^>]*id="cpcv-signing_place"[^>]*placeholder="Ex.: Vila Real"/.test(html), 'o local deixou de ser um campo de uma linha');
    assert.ok(/<input[^>]*id="cpcv-signing_date"[^>]*type="date"|<input[^>]*type="date"[^>]*id="cpcv-signing_date"/.test(html), 'a data não é um seletor de data');
    assert.ok(plain(html).includes('Guardar elementos'), 'falta o botão de guardar');
    // What comes from the process stays read-only.
    assert.ok(!/id="cpcv-[^"]*"[^>]*value="Maria Proprietária"/.test(html));
});

test('um campo já preenchido traz o valor guardado', () => {
    const html = cardHtml(true);
    assert.ok(/<textarea[^>]*id="cpcv-seller_address"[^>]*>Rua Direita, 10<\/textarea>/.test(html), html.slice(0, 800));
    assert.ok(/value="2026-10-15"/.test(html), 'a data não voltou ao formato do seletor');
});

test('quem só vê o processo não recebe campos: lê o valor ou «[a preencher]» (controlo)', () => {
    const html = cardHtml(false, false);
    assert.ok(!html.includes('id="cpcv-seller_address"'), 'saiu um campo para quem não pode editar');
    assert.ok(plain(html).includes('[a preencher]'));
    assert.ok(!plain(html).includes('Guardar elementos'));
});

// ------------------------------------------------ 2. counter and completion
test('com elementos em falta, o contador diz quantos (4)', () => {
    const text = plain(cardHtml(false));
    assert.ok(text.includes('Faltam 4 elementos para a minuta ficar completa.'), text.slice(0, 900));
    assert.ok(!text.includes('Minuta completa'));
});

test('a zero, diz que a minuta está completa e pronta para o Francisco validar', () => {
    const text = plain(cardHtml(true));
    assert.ok(text.includes('Minuta completa. Está pronta para o Francisco validar antes da assinatura.'), text.slice(0, 900));
    assert.ok(!text.includes('Faltam'), 'o contador continuou lá');
});

// ------------------------------------------------ 3. clause lines say how
test('«Sinal» em falta diz como se define; já definido, remete para a cláusula', () => {
    const missing = plain(cardHtml(false));
    assert.ok(missing.includes('Fica definido quando uma cláusula tiver «Sinal» no título.'), missing.slice(0, 900));
    const done = plain(cardHtml(true));
    assert.ok(done.includes('ver Cláusula 1.ª'));
    assert.ok(!done.includes('Fica definido quando'), 'a dica ficou depois de definido');
});

// ------------------------------------------------ 4. the print page
const printText = (complete) => plain(renderPage(CpcvPrint, { process: { number: 'LFI.09.001' }, sections: sections({ complete }), clauses: [], changes_since_snapshot: [] })).replace(/ ,/g, ',');

test('impressão completa: fecha com o local e a data, sem nada por preencher', () => {
    const text = printText(true);
    assert.ok(text.includes('Local e data: Vila Real, 15 de outubro de 2026'), text);
    assert.ok(text.includes('Todos os elementos estão preenchidos.'));
    assert.ok(!text.includes('[a preencher]'), 'ficou «[a preencher]» no contrato completo');
    // Place and date close the contract; they are not a section at the top.
    assert.ok(text.indexOf('Local e data') > text.indexOf('O promitente-comprador'), 'local e data antes das assinaturas');
});

test('impressão incompleta: conta o que falta e diz onde se completa (controlo)', () => {
    const text = printText(false);
    assert.ok(text.includes('Faltam 4 elementos marcados entre [parêntesis retos] — completam-se no bloco CPCV do processo.'), text.slice(0, 600));
    assert.ok(text.includes('Local e data: [a preencher], [a preencher]'), text);
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
