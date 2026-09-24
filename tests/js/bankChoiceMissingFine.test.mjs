// LF-100234 — um banco sem FINE não é uma opção.
//
// A nota de aviso já dizia certo ("Santander, CA e Bankinter ainda não
// enviaram a FINE"), mas a coluna continuava totalmente clicável e o botão
// "Avançar" ativava-se na mesma. Reproduz o que o cliente via, no HTML real
// da página (resources/js/Pages/Public/BankChoice.jsx).
//
// Correr: `node tests/js/bankChoiceMissingFine.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const BankChoice = await loadPage('Public/BankChoice.jsx');

const bank = (name) => ({
    bank_name: name,
    prestacao: '350,00€',
    duracao: '30',
    seguro_vida: '40,00€',
    multirriscos: '20,00€',
});

test('um banco sem FINE não tem o quadrado de seleção, mesmo com valores completos', () => {
    const html = renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [{
            index: 0, name: null, type: 'fixa', loan_amount: '150000,00€',
            banks: [bank('CGD'), bank('BPI')],
            // Só o BPI tem FINE — a mesma forma que
            // SimulationMapService::finesForScenario devolve (bank_name → id).
            finesByBank: { BPI: 42 },
        }],
        defaultScenarioIndex: 0,
        defaultView: 'mensal',
    });

    assert.ok(html.includes('aria-label="Selecionar BPI"'), 'BPI (com FINE) tem o botão de seleção');
    assert.ok(!html.includes('aria-label="Selecionar CGD"'), 'CGD (sem FINE) não tem botão de seleção');

    // A coluna do cabeçalho do CGD também fica desativada.
    const cgdHeader = html.slice(Math.max(0, html.indexOf('>CGD<') - 400), html.indexOf('>CGD<'));
    assert.ok(cgdHeader.includes('disabled'), 'o botão de cabeçalho do CGD está desativado');
});

test('sem nenhum banco com FINE, nenhum fica selecionável', () => {
    const html = renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [{
            index: 0, name: null, type: 'fixa', loan_amount: '150000,00€',
            banks: [bank('CGD'), bank('CA'), bank('UCI')],
            finesByBank: {},
        }],
        defaultScenarioIndex: 0,
        defaultView: 'mensal',
    });

    assert.ok(!html.includes('aria-label="Selecionar'), 'nenhum banco tem o botão de seleção');
});

test('um banco sem FINE mas TAMBÉM sem valores continua a comportar-se como antes (sem regressão)', () => {
    // Coluna sem números nenhuns: já não era selecionável antes deste cartão
    // (bankHasValue) — confirma que a nova condição não mascara a antiga.
    const html = renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [{
            index: 0, name: null, type: 'fixa', loan_amount: '150000,00€',
            banks: [bank('CGD'), { bank_name: 'BPI' }],
            finesByBank: { CGD: 1, BPI: 2 },
        }],
        defaultScenarioIndex: 0,
        defaultView: 'mensal',
    });

    assert.ok(html.includes('aria-label="Selecionar CGD"'), 'CGD (com valores e FINE) continua selecionável');
    assert.ok(!html.includes('aria-label="Selecionar BPI"'), 'BPI (sem valores, apesar da FINE) continua sem botão');
});

console.log(`\n${passed} testes OK`);
