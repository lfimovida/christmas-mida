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
import { readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { midaPageContext } from '../../resources/js/Components/Mida/pageContext.js';
import { markFormOpen, stashPrefill, takePrefill } from '../../resources/js/Components/Mida/prefill.js';

test('o detalhe de um processo manda o caminho e o id do processo', () => {
    assert.deepEqual(
        midaPageContext({ component: 'ProcessManagement/Detail', url: '/processos/detalhe/LFS.10.1?tab=docs', props: { proposal: { id: 42, number: 'LFS.10.1' } } }),
        // LF-100712 — «?tab=docs» só deixa a marca other_query (sem o valor).
        { path: '/processos/detalhe/LFS.10.1', record: { type: 'process', id: 42 }, other_query: true },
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

// A fiação: sem estas linhas, as funções acima passam e a feature não existe.
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const source = (path) => readFileSync(resolve(root, path), 'utf8');

test('o widget manda a página com cada pergunta e guarda o prefill antes de navegar', () => {
    const widget = source('resources/js/Components/Mida/MidaWidget.jsx');
    assert.match(widget, /if \(livePage\.props\?\.midaPlatformActions\) client\.page = midaPageContext\(livePage\);/);
    assert.match(widget, /stashPrefill\(action\.prefill\);\s*setStage\(false\);/);
});

test('o formulário «Nova lead» lê o prefill e só abre o modal (não submete)', () => {
    const leads = source('resources/js/Pages/Leads/Index.jsx');
    const start = leads.indexOf('takePrefill("lead_create"');
    assert.ok(start > 0, 'o efeito de prefill existe');
    const effect = leads.slice(start, leads.indexOf('const applyFilter'));
    assert.match(effect, /setShowCreate\(true\)/);
    assert.doesNotMatch(effect, /post\(|handleCreate|router\./);
});

test('uma navegação sem prefill limpa o que estava pendente', () => {
    stashPrefill({ form: 'lead_create', values: { name: 'Ana' } }, 0);
    stashPrefill(undefined, 0);
    assert.equal(takePrefill('lead_create', ['name'], 1), null);
});

// Revisão #794 (F3): open_page({form: 'lead_create'}) sem valores dizia que
// abria o formulário e o modal ficava fechado.
test('um pedido de formulário sem valores abre o formulário vazio', () => {
    for (const prefill of [{ form: 'lead_create', values: [] }, { form: 'lead_create', values: {} }, { form: 'lead_create' }, { form: 'lead_create', values: { status: 'ganho' } }]) {
        stashPrefill(prefill, 0);
        assert.deepEqual(takePrefill('lead_create', ['name'], 1), {}, JSON.stringify(prefill));
        assert.equal(takePrefill('lead_create', ['name'], 2), null, 'continua a ser de uma só vez');
    }
});

test('o formulário «Nova lead» abre o modal com qualquer pedido, mesmo vazio', () => {
    const leads = source('resources/js/Pages/Leads/Index.jsx');
    const effect = leads.slice(leads.indexOf('takePrefill("lead_create"'), leads.indexOf('const applyFilter'));
    assert.match(effect, /if \(!values\) return;/);
    assert.doesNotMatch(effect, /Object\.keys\(values\)\.length/);
});

// LF-100712 — o formulário aberto vai no contexto só enquanto está aberto.
test('o contexto diz que formulário está aberto, e deixa de o dizer ao fechar', () => {
    markFormOpen('lead_create', true);
    assert.deepEqual(midaPageContext({ component: 'Leads/Index', url: '/leads', props: {} }), { path: '/leads', record: null, open_form: 'lead_create' });
    markFormOpen('outro_form', false);
    assert.equal(midaPageContext({ component: 'Leads/Index', url: '/leads', props: {} }).open_form, 'lead_create', 'fechar outro não limpa este');
    markFormOpen('lead_create', false);
    assert.deepEqual(midaPageContext({ component: 'Leads/Index', url: '/leads', props: {} }), { path: '/leads', record: null });
});

test('o ecrã das leads marca o formulário aberto enquanto o modal está montado', () => {
    const leads = source('resources/js/Pages/Leads/Index.jsx');
    assert.match(leads, /markFormOpen\("lead_create", showCreate\);\s*return \(\) => markFormOpen\("lead_create", false\);\s*\}, \[showCreate\]\);/);
});

test('o contexto leva só o mês/ano do URL, e só inteiros', () => {
    assert.deepEqual(midaPageContext({ component: 'Comissoes/Consultor', url: '/comissoes?month=10&year=2026&search=Rui', props: {} }),
        { path: '/comissoes', record: null, query: { month: 10, year: 2026 }, other_query: true });
    assert.deepEqual(midaPageContext({ component: 'Comissoes/Consultor', url: '/comissoes?month=10&year=2026', props: {} }),
        { path: '/comissoes', record: null, query: { month: 10, year: 2026 } });
    assert.deepEqual(midaPageContext({ component: 'Comissoes/Consultor', url: '/comissoes?month=x', props: {} }), { path: '/comissoes', record: null });
});

// LF-100712 — cada formulário que o open_page pode preencher tem de dizer à
// Mida quando está aberto; senão a guarda de repetição fica cega para ele.
test('cada formulário de PREFILL_FORMS marca markFormOpen num ecrã', () => {
    const php = source('app/Services/Mida/MidaNavigation.php');
    const block = php.slice(php.indexOf('public const PREFILL_FORMS'), php.indexOf('public const RECORD_PAGES'));
    const forms = [...block.matchAll(/'(\w+)' => \[\s*'route'/g)].map((m) => m[1]);
    assert.ok(forms.length > 0, 'leu o catálogo');
    const pages = readdirSync(resolve(root, 'resources/js/Pages'), { recursive: true })
        .filter((f) => /\.(jsx|js|tsx)$/.test(f))
        .map((f) => source('resources/js/Pages/' + f));
    for (const form of forms) {
        // A chamada que MARCA aberto (a de limpeza, com false, não chega).
        const marks = new RegExp(`markFormOpen\\("${form}", (?!false\\))`);
        assert.ok(pages.some((code) => marks.test(code)), `${form} sem markFormOpen`);
    }
});
