// LF-1159 — o ESTADO de um contrato expurgado, no HTML que as duas páginas dão.
//
// Correr: `node tests/js/contractPurgedStatus.test.mjs`
//
// Porquê aqui e não só no Utils: este estado já foi corrigido três vezes, uma
// camada de cada vez — primeiro a nota de rodapé, depois o pedido de entrega
// nova, e só depois o selo e a frase. Todas as vezes o Utils ficou verde e o
// ecrã continuou a mentir, porque quem derivava o estado era a PÁGINA, a partir
// do `status` da linha (que continua 'submitted' depois da purga). Por isso a
// asserção é sobre o HTML renderizado: enquanto o ecrã disser «aguarda
// validação» sobre ficheiros que já não existem, este teste fica vermelho.
import assert from 'node:assert';
import { loadPage, loadComponent, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const TraineeContract = await loadPage('Academy/Trainee/Contract.jsx');
const ConsultantContractReview = await loadComponent('Components/Academy/ConsultantContractReview.jsx');

const auth = { user: { name: 'Joana Martins' } };
const trainee = { id: 7, name: 'Joana Martins', status: 'in_progress' };

/** Uma entrega feita e nunca decidida, com as DUAS marcas de purga. */
const bothMarks = {
    status: 'submitted',
    submitted_at: '2026-01-10T10:00:00Z',
    generated_at: '2026-01-02T10:00:00Z',
    id_document_purged_at: '2026-03-01T03:20:00Z',
    id_document_purge_reason: 'expired',
    contract_purged_at: '2026-07-01T03:20:00Z',
    contract_purge_reason: 'unconverted',
    has_signed_contract: false,
    has_id_document: false,
};

/** A mesma entrega, viva: é o controlo que prova que o ecrã normal não mudou. */
const live = {
    ...bothMarks,
    id_document_purged_at: null,
    id_document_purge_reason: null,
    contract_purged_at: null,
    contract_purge_reason: null,
    has_signed_contract: true,
    has_id_document: true,
};

const traineeHtml = (contract) => plain(renderPage(TraineeContract, { auth, trainee, contract, limits: {} }));
const academyHtml = (contract) => plain(renderPage(ConsultantContractReview, {
    trainee: { ...trainee, candidate: { cargo_pretendido: 'Consultor' }, user: { agent_code: 'LF123' } },
    contract: { ...contract, id: 1 },
    nextAgentCode: 'LF124',
}));

// ---------------------------------------------------------------- área do formando

test('o formando não lê «aguarda validação» sobre um contrato eliminado', () => {
    const html = traineeHtml(bothMarks);

    assert.ok(!html.includes('Aguarda a validação'), 'ninguém está à espera de validar: os ficheiros saíram do disco');
    assert.ok(!html.includes('aguarda validação'), 'nem no selo de estado');
    assert.ok(html.includes('já não há nada para validar'), 'e diz-se porquê');
    assert.ok(html.includes('Contrato eliminado'), 'o selo nomeia a eliminação');
});

test('e não lhe é oferecido substituir uma entrega que o backend recusa', () => {
    const html = traineeHtml(bothMarks);

    assert.ok(!html.includes('Enganei-me'), 'o botão abria um formulário que o acceptsSubmission() recusa');
    assert.ok(!html.includes('volte a entregar'), 'nem se pede uma entrega nova sem minuta para assinar');
});

test('o caminho real continua escrito na página', () => {
    const html = traineeHtml(bothMarks);

    assert.ok(html.includes('volte a fazer um teste da Academia'), 'é a aprovação num teste que gera a minuta nova');
});

test('controlo: uma entrega viva continua a aguardar validação, com o botão', () => {
    const html = traineeHtml(live);

    assert.ok(html.includes('Aguarda a validação'), 'o ecrã normal não pode ter mudado');
    assert.ok(html.includes('Enganei-me'), 'e o formando continua a poder substituir a entrega');
    assert.ok(!html.includes('Contrato eliminado'), 'sem marcas, nada de eliminação');
});

// ------------------------------------------------------------------ lado da Academia

test('a Academia não lê «aguarda validação» sobre um contrato eliminado', () => {
    const html = academyHtml(bothMarks);

    assert.ok(!html.includes('aguarda validação'), 'não há nada à espera de decisão');
    assert.ok(html.includes('Contrato eliminado'), 'o selo diz o que aconteceu');
});

test('e não lhe são oferecidos os botões de validar ou rejeitar', () => {
    const html = academyHtml(bothMarks);

    assert.ok(!html.includes('Validar assinatura e converter'), 'validar o quê? o ficheiro não existe');
    assert.ok(!html.includes('Rejeitar'), 'nem rejeitar');
});

test('controlo: com os ficheiros no disco, a Academia decide como sempre', () => {
    const html = academyHtml(live);

    assert.ok(html.includes('aguarda validação'), 'o ecrã normal não pode ter mudado');
    assert.ok(!html.includes('Contrato eliminado'), 'sem marcas, nada de eliminação');
});

console.log(`\n${passed} testes passaram.`);
