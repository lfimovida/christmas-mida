// H1 — uma célula EM BRANCO não é 0€, e um total a que falta uma parcela não é
// comparável. Asserções sobre o HTML REAL da página do cliente
// (resources/js/Pages/Public/BankChoice.jsx), não sobre as funções auxiliares:
// o bug vivia precisamente na fronteira entre as duas — `{val || "—"}` nunca
// disparava, porque simFmtMoney(0) === "0,00€" é uma string verdadeira.
//
// O que se reproduz aqui é o incidente medido na biblioteca real:
//
//                                CGD          BPI     SANTANDER
//   Duração                       30           30           —
//   Seguro de Vida         14400,00€      0,00€        0,00€
//   Custo total da operação 348000,00€  333600,00€    4200,00€
//
// O BPI parecia 14.400€ mais barato só porque a cotação SOAP da Real Vida
// falhou e a célula ficou (deliberadamente) em branco; o Santander "ganhava"
// por 80× por lhe faltar a Duração. Sem um único aviso na página onde a escolha
// de banco fica registada.
//
// Correr: `node tests/js/bankChoiceMissingValues.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const BankChoice = await loadPage('Public/BankChoice.jsx');

/**
 * Um cenário do backend tal como SimulationMapService::clientScenarios o envia.
 *
 * PORQUE É QUE O `finesByBank` É DERIVADO DOS BANCOS (e não `{}`, como estava):
 * em 08/09 a nota de "total incompleto" ganhou duas redações (simulationMap.js,
 * `hasFine`). A um banco que ainda NÃO entregou a FINE diz-se «BPI ainda não
 * enviou a FINE»; a um banco que TEM FINE mas a quem falta uma parcela diz-se
 * «BPI — falta Seguro de Vida, que a tua Gestora de Crédito completa». Antes, a
 * primeira frase era dita aos dois casos — pedia-se à GC que preenchesse campos
 * que ela não tinha.
 *
 * O `finesByBank: {}` deste helper punha TODAS as colunas no primeiro caso, e o
 * ficheiro ficou a afirmar frases que o cenário que ele próprio montava já não
 * podia produzir. O que estes testes verificam é a supressão do total por falta
 * de parcelas — logo, o cenário tem de ser o de bancos COM FINE. Não se mexeu
 * numa única asserção de comportamento: só o cenário passou a ser o que as
 * asserções sempre descreveram.
 *
 * (Foi por isso, e não por um defeito de produção, que este ficheiro estava
 * vermelho quando o #352 o trouxe de volta à cadeia — [[LF-1423]]. A revisão do
 * #352 renderizou a página nos dois estados e confirmou: o total do BPI é
 * suprimido nos dois, muda só a frase.)
 *
 * A outra redação — a do banco que ainda não enviou a FINE — tem ficheiro
 * próprio: tests/js/bankChoiceMissingFine.test.mjs (LF-100234).
 */
const scenario = (banks) => ({
    index: 0,
    name: null,
    type: 'fixa',
    loan_amount: '150000,00€',
    banks,
    finesByBank: Object.fromEntries(banks.map((b) => [b.bank_name, { id: 1 }])),
});

/** Coluna completa: todas as parcelas de todos os totais preenchidas. */
const completeBank = (name, over = {}) => ({
    bank_name: name,
    loan_amount: '150000,00€',
    valor_aquisicao: '200000,00€',
    prestacao: '350,00€',
    duracao: '30',
    seguro_vida: '40,00€',
    multirriscos: '20,00€',
    outras_obrigacoes: '202,80€',
    custos_operacao: '915,00€',
    impostos_escritura: '8500,00€',
    ...over,
});

const render = (banks, defaultView) =>
    plain(renderPage(BankChoice, {
        token: 'tok',
        processNumber: 'LFS.01.001',
        scenarios: [scenario(banks)],
        defaultScenarioIndex: 0,
        defaultView,
    }));

/** O texto de uma linha da tabela: o que vem a seguir ao rótulo. */
const row = (html, label) => html.slice(html.indexOf(label) + label.length).slice(0, 90);

/** Um "0,00€" que NÃO faça parte de um número maior (410,00€ contém "0,00€"). */
const hasBareZeroEuro = (html) => /(?<![\d.,])0,00€/.test(html);

// -- A célula em branco -----------------------------------------------------

test('uma coluna sem Seguro de Vida mostra "—" e nunca um 0,00€ inventado', () => {
    const html = render([completeBank('CGD'), completeBank('BPI', { seguro_vida: null })], 'mensal');

    // A linha do Seguro de Vida: CGD com valor, BPI com travessão.
    const seguro = row(html, 'Seguro de Vida');
    assert.ok(seguro.includes('40,00€'), `a coluna do CGD mantém o seu valor; obtido: ${seguro}`);
    assert.ok(seguro.includes('—'), `a coluna do BPI sai como travessão; obtido: ${seguro}`);

    // Nenhum valor do fixture é zero, por isso um "0,00€" só pode ter sido
    // sintetizado a partir de um branco — é exatamente o bug.
    assert.ok(!hasBareZeroEuro(html), 'nenhum 0,00€ pode nascer de uma célula vazia');
});

test('o total da coluna incompleta é suprimido e explicado por extenso', () => {
    const html = render([completeBank('CGD'), completeBank('BPI', { seguro_vida: null })], 'mensal');

    // 350 + 40 + 20 = 410,00€ para o CGD; para o BPI, nada.
    const totais = row(html, 'Despesas Totais');
    assert.ok(totais.includes('410,00€'), `o total do CGD é apresentado; obtido: ${totais}`);
    assert.ok(totais.includes('total incompleto'), `o total do BPI é suprimido; obtido: ${totais}`);

    assert.ok(
        html.includes('Total incompleto: BPI — falta Seguro de Vida'),
        'o aviso nomeia a coluna e a linha em falta'
    );
});

test('sem Duração o "Custo total da operação" não é apresentado', () => {
    const html = render([completeBank('CGD'), completeBank('SANTANDER', { duracao: null })], 'final');

    assert.ok(html.includes('SANTANDER — falta Duração'), 'o aviso nomeia a Duração em falta');

    // CGD: (350+40+20)×12×30 + 202,80 + 915 + 8.500 = 157217,80€
    const totais = row(html, 'Custo total da operação');
    assert.ok(totais.includes('157217,80€'), `o total do CGD continua a ser apresentado; obtido: ${totais}`);
    assert.ok(totais.includes('total incompleto'), `o do Santander não; obtido: ${totais}`);
});

// -- O zero genuíno ---------------------------------------------------------

test('um 0 escrito pela GC continua a valer zero e mantém o total comparável', () => {
    const html = render(
        [completeBank('CGD'), completeBank('BPI', { prestacao: '333,00€', seguro_vida: '0,00€', multirriscos: '0,00€' })],
        'mensal'
    );

    assert.ok(!html.includes('total incompleto'), 'um zero escrito à mão não é uma célula em falta');
    assert.ok(!html.includes('Total incompleto'), 'e não gera aviso nenhum');

    const totais = row(html, 'Despesas Totais');
    assert.ok(totais.includes('410,00€'), `CGD; obtido: ${totais}`);
    assert.ok(totais.includes('333,00€'), `BPI = 333 + 0 + 0; obtido: ${totais}`);
});

// -- Escritura --------------------------------------------------------------

test('sem IMT/Selo o total de escritura do 1º mês não é apresentado como completo', () => {
    const html = render(
        [completeBank('CGD'), completeBank('BPI', { impostos_escritura: null })],
        'primeiroMes'
    );

    assert.ok(
        html.includes('BPI — falta Impostos de escritura (IMT + Selo)'),
        'o aviso nomeia os impostos em falta'
    );

    // CGD: 202,80 + 915 + 8.500 = 9617,80€
    const totais = row(html, 'Despesas Totais');
    assert.ok(totais.includes('9617,80€'), `o total de escritura do CGD é apresentado; obtido: ${totais}`);
    assert.ok(totais.includes('total incompleto'), `o do BPI não; obtido: ${totais}`);
});

// -- M4: os títulos dizem o que a tabela contém -----------------------------

test('as vistas de custos não se chamam "Poupança"', () => {
    const banks = [completeBank('CGD')];

    assert.ok(render(banks, 'mensal').includes('Custos Mensais'));
    assert.ok(render(banks, 'anual').includes('Custos Anuais'));
    assert.ok(render(banks, 'final').includes('Custo Total Até ao Fim do Empréstimo'));

    for (const view of ['primeiroMes', 'mensal', 'anual', 'final']) {
        assert.ok(
            !render(banks, view).includes('Poupança'),
            `a vista ${view} é uma tabela de CUSTOS, não de poupanças`
        );
    }
});

// -- A coluna «ATUAL» de uma transferência ----------------------------------

test('a coluna ATUAL não apresenta um total que se possa subtrair ao do banco', () => {
    // O exemplo canónico do FineReportWriter: prestação atual 1.051,51€, CGD
    // 951,59€, seguro de vida do CGD 30,34€. A coluna ATUAL não traz o que o
    // cliente paga hoje de seguros — é a forma NORMAL desta coluna.
    //
    // Com o total da ATUAL a ser apresentado como comparável, o cliente lia uma
    // poupança de 69,58€/mês (1.051,51 − 981,93) enquanto o email dizia
    // 99,92€/mês: dois números, uma palavra, nenhuma autoridade. Agora a ATUAL
    // não produz total nenhum, e sobra a definição do email.
    const html = render([
        { bank_name: 'ATUAL', prestacao: '1051,51€', duracao: '30' },
        completeBank('CGD', { prestacao: '951,59€', seguro_vida: '30,34€', multirriscos: '0,00€' }),
    ], 'mensal');

    const totais = row(html, 'Despesas Totais');
    // CGD: 951,59 + 30,34 + 0 = 981,93€
    assert.ok(totais.includes('981,93€'), `o total do CGD é apresentado; obtido: ${totais}`);
    assert.ok(totais.includes('total incompleto'), `o da ATUAL não; obtido: ${totais}`);
    // O `scenario()` dá FINE a todas as colunas, por isso a nota sai na forma
    // "falta X". O que se afirma aqui é a SUPRESSÃO do total da ATUAL e o facto
    // de a razão ser dita; qual das duas redações a ATUAL merece em produção é
    // outra conversa, e não é o que este teste protege.
    assert.ok(
        html.includes('ATUAL — falta Seguro de Vida, Multirriscos'),
        'e diz-se porquê'
    );
    // Nada na página oferece a subtração rival.
    assert.ok(!html.includes('69,58'), 'não há poupança implícita a 69,58€');
});

console.log(`\n${passed} testes OK`);
