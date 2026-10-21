// LF-100369 F6 — o separador (?tab=) e a página (?pagina=) têm de sobreviver à
// visita Inertia seguinte. Revisão rev-b do PR 2: com um replaceState só no
// history, o router do Inertia repunha o URL antigo no início de cada visita
// (gravar uma nota, «Editar», uma ligação), e o redirect-back e o «voltar»
// caíam no primeiro separador / na página 1.
//
// Usa o router VERDADEIRO do @inertiajs/core (a versão fixada no lock), com um
// window mínimo: o que se prova é o comportamento da biblioteca, não de um
// duplo escrito à medida do teste.
//
// Correr: `node tests/js/inertiaUrl.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';

function freshWindow(path) {
    const history = {
        state: null,
        replaceState(state, _t, url) {
            this.state = state;
            const u = new URL(url, window.location.href);
            window.location.href = u.toString();
            window.location.search = u.search;
        },
    };
    globalThis.window = { location: { href: 'https://lf.test' + path, search: new URL('https://lf.test' + path).search }, history };
    globalThis.document = { querySelectorAll: () => [] };
}

freshWindow('/processos/detalhe/280');
const { router } = await import('@inertiajs/core');
const { replaceUrlKeepingInertia } = await import('../../resources/js/lib/inertiaUrl.js');

function setup() {
    freshWindow('/processos/detalhe/280');
    router.page = { component: 'ProcessManagement/Detail', url: '/processos/detalhe/280', props: { a: 1 } };
    window.history.state = router.page;
}

// O que o Inertia faz no início de qualquer visita, antes do pedido sair.
const startOfVisit = () => router.saveScrollPositions();

test('âncora: só com history.replaceState, a visita seguinte apaga o ?tab=', () => {
    setup();
    window.history.replaceState({ ...window.history.state, url: '/processos/detalhe/280?tab=notas' }, '', 'https://lf.test/processos/detalhe/280?tab=notas');
    assert.equal(window.location.search, '?tab=notas', 'premissa: o URL mudou');
    startOfVisit();
    assert.equal(window.location.search, '', 'o defeito que a revisão mediu reproduz-se aqui');
});

test('pelo router do Inertia, o ?tab= sobrevive à visita seguinte', () => {
    setup();
    replaceUrlKeepingInertia('https://lf.test/processos/detalhe/280?tab=notas', router);
    assert.equal(window.location.search, '?tab=notas');
    startOfVisit();
    assert.equal(window.location.search, '?tab=notas');
    assert.equal(window.history.state.url, '/processos/detalhe/280?tab=notas', 'o «voltar» repõe esta entrada');
    assert.equal(window.history.state.props.a, 1, 'o resto da página do Inertia fica igual');
});

test('sem router (fora do Inertia), escreve no history com o url no estado', () => {
    setup();
    replaceUrlKeepingInertia('https://lf.test/equipa?pagina=3', null);
    assert.equal(window.location.search, '?pagina=3');
    assert.equal(window.history.state.url, '/equipa?pagina=3');
});
