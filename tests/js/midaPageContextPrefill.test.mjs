// LF-1559 — o que o widget da Mida manda sobre a página, e os valores que um
// open_page deixa para o formulário de destino.
//
// O servidor volta a verificar tudo (MidaPageContext); aqui prende-se só que o
// cliente lê o registo certo de cada página, larga o que não é um id inteiro, e
// que o pré-preenchimento é de uma só vez, só com os campos do formulário e
// com prazo.
//
//   node --test tests/js/midaPageContextPrefill.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { midaPageContext } from '../../resources/js/Components/Mida/pageContext.js';
import { stashPrefill, takePrefill } from '../../resources/js/Components/Mida/prefill.js';

test('o detalhe de um processo manda o caminho e o id do processo', () => {
    assert.deepEqual(
        midaPageContext({ component: 'ProcessManagement/Detail', url: '/processos/detalhe/LFS.10.1?tab=docs', props: { proposal: { id: 42, number: 'LFS.10.1' } } }),
        { path: '/processos/detalhe/LFS.10.1', record: { type: 'process', id: 42 } },
    );
});

test('casa, lead e proposta de seguro leem cada uma o seu prop', () => {
    assert.deepEqual(midaPageContext({ component: 'Admin/Houses/Edit', url: '/admin/imoveis/7/editar', props: { house: { id: 7 } } }).record, { type: 'house', id: 7 });
    assert.deepEqual(midaPageContext({ component: 'Leads/Show', url: '/leads/9', props: { lead: { id: 9 } } }).record, { type: 'lead', id: 9 });
    assert.deepEqual(midaPageContext({ component: 'Proposal/ReviewInsuranceProposal', url: '/x', props: { proposal: { id: 3 } } }).record, { type: 'insurance_proposal', id: 3 });
});

test('uma página sem registo manda só o caminho', () => {
    assert.deepEqual(midaPageContext({ component: 'Leads/Index', url: '/leads', props: { lead: { id: 9 } } }), { path: '/leads', record: null });
});

test('um id que não é inteiro positivo (proposta de teste do Formando) não é registo', () => {
    assert.equal(midaPageContext({ component: 'Proposal/ReviewInsuranceProposal', url: '/x', props: { proposal: { id: 'mock_proposal_1' } } }).record, null);
    assert.equal(midaPageContext({ component: 'Leads/Show', url: '/x', props: { lead: { id: -1 } } }).record, null);
});

test('um URL que não é local não manda contexto nenhum', () => {
    assert.equal(midaPageContext({ component: 'Leads/Show', url: '//evil.example/leads/9', props: { lead: { id: 9 } } }), null);
    assert.equal(midaPageContext(null), null);
});

test('o pré-preenchimento é lido uma só vez e só com os campos do formulário', () => {
    stashPrefill({ form: 'lead_create', values: { name: 'Ana', status: 'ganho', phone: 912 } }, 1000);
    assert.equal(takePrefill('outro_form', ['name'], 1001), null, 'outro formulário não consome nem lê');
    stashPrefill({ form: 'lead_create', values: { name: 'Ana', status: 'ganho', phone: 912 } }, 1000);
    assert.deepEqual(takePrefill('lead_create', ['name', 'phone'], 1001), { name: 'Ana' });
    assert.equal(takePrefill('lead_create', ['name', 'phone'], 1002), null, 'segunda leitura vazia');
});

test('o pré-preenchimento expira', () => {
    stashPrefill({ form: 'lead_create', values: { name: 'Ana' } }, 0);
    assert.equal(takePrefill('lead_create', ['name'], 61_000), null);
});

test('uma navegação sem prefill limpa o que estava pendente', () => {
    stashPrefill({ form: 'lead_create', values: { name: 'Ana' } }, 0);
    stashPrefill(undefined, 0);
    assert.equal(takePrefill('lead_create', ['name'], 1), null);
});
