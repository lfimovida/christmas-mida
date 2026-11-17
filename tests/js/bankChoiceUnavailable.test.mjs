// M2 — um cenário renumerado nunca é substituído em silêncio.
//
// scenario_index é a POSIÇÃO no array e o mapa é apagado-e-recriado a cada
// gravação automática, por isso apagar um separador renumera todos os de baixo.
// Um cliente a quem foi enviada a "Taxa fixa" podia abrir o link e ver outro
// cenário de taxa — e a confirmação era validada contra o substituto, por isso
// passava. O servidor passa a falhar FECHADO (BankChoiceController::show); aqui
// verifica-se o que o cliente vê nessa situação, no HTML real da página.
//
// Correr: `node tests/js/bankChoiceUnavailable.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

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

test('a simulação indisponível diz-se por extenso e não mostra tabela nenhuma', () => {
    const html = plain(renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        // O servidor esvazia a lista quando o cenário enviado não resolve.
        scenarios: [],
        defaultScenarioIndex: 0,
        scenarioUnavailable: true,
    }));

    assert.ok(html.includes('Esta simulação já não está disponível'), 'o estado é explícito');
    assert.ok(html.includes('contacta-nos'), 'e diz ao cliente o que fazer');

    // Nada de comparação: sem tabela, sem totais, sem botão de confirmar.
    assert.ok(!html.includes('Despesas Totais'), 'não há tabela de comparação');
    assert.ok(!html.includes('Avançar com a escolha do banco'), 'não há botão de confirmar');
    assert.ok(
        !html.includes('As simulações ainda não estão disponíveis'),
        'não se confunde com o estado "ainda não preenchido"'
    );
});

test('com o cenário resolvido a página é a de sempre', () => {
    const html = plain(renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [{ index: 1, name: null, type: 'fixa', loan_amount: '150000,00€', banks: [bank('CGD')], finesByBank: {} }],
        defaultScenarioIndex: 0,
        scenarioUnavailable: false,
        defaultView: 'mensal',
    }));

    assert.ok(!html.includes('Esta simulação já não está disponível'), 'sem estado de indisponível');
    assert.ok(html.includes('Despesas Totais'), 'a tabela está lá');
    assert.ok(html.includes('410,00€'), 'com o total do CGD');
});

// LF-100127 — processo concluído: o link fecha por inteiro. O servidor só manda
// `linkUnavailable` (sem nome, sem mapa, sem FINEs); mesmo que mandasse
// cenários, a página não os mostra.
test('processo concluído: a página diz que o link já não está disponível e não mostra nada do processo', () => {
    const html = plain(renderPage(BankChoice, {
        token: 'tok',
        linkUnavailable: true,
        isClosed: true,
        clientName: 'João Silva',
        scenarios: [{ index: 0, name: null, type: 'fixa', loan_amount: '150000,00€', banks: [bank('CGD')], finesByBank: { CGD: 7 } }],
        defaultView: 'mensal',
    }));

    assert.ok(html.includes('Este link já não está disponível'), 'o estado é explícito');
    assert.ok(html.includes('contacte a sua Gestora de Crédito'), 'em pt-PT formal, com o que fazer');
    assert.ok(!html.includes('Despesas Totais'), 'não há tabela de comparação');
    assert.ok(!html.includes('Ver FINE'), 'não há links para as FINEs');
    assert.ok(!html.includes('João Silva'), 'nem o nome do cliente');
});

console.log(`\n${passed} testes OK`);
