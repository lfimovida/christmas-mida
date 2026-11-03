// LF-1553 — as regras puras do motor das visitas guiadas (lib/guidedTour.js),
// sem browser. O comportamento no DOM está no guidedTourEngine.test.mjs.
//
// Correr: `node tests/js/guidedTourRules.test.mjs`
import test from 'node:test';
import assert from 'node:assert/strict';
import {
    balloonPosition,
    effectiveProgress,
    pageMatches,
    requestedTourKey,
    shouldAutoStart,
    tourLink,
    withoutTourParam,
} from '../../resources/js/lib/guidedTour.js';

const origin = 'https://lf.example';
const tour = { key: 'pagina-inicial', version: 3, auto: true, page: 'Homepage/' };

test('primeiro acesso: abre sem progresso, e de novo quando a versão sobe', () => {
    assert.equal(shouldAutoStart(tour, undefined), true, 'nunca vista');
    assert.equal(shouldAutoStart(tour, { version: 3, status: 'seen' }), false, 'vista na versão atual');
    assert.equal(shouldAutoStart(tour, { version: 3, status: 'skipped' }), false, 'saltada na versão atual');
    assert.equal(shouldAutoStart(tour, { version: 2, status: 'seen' }), true, 'vista numa versão anterior');
    assert.equal(shouldAutoStart({ ...tour, auto: false }, undefined), false, 'uma visita só a pedido nunca abre sozinha');
});

test('a visita pertence à página: prefixo com «/», nome exato sem', () => {
    assert.equal(pageMatches(tour, 'Homepage/Consultant'), true);
    assert.equal(pageMatches(tour, 'Homepage/CEO'), true);
    assert.equal(pageMatches(tour, 'HomepageX'), false);
    const processos = { page: 'ProcessManagement/Index' };
    assert.equal(pageMatches(processos, 'ProcessManagement/Index'), true);
    assert.equal(pageMatches(processos, 'ProcessManagement/Index2'), false);
    assert.equal(pageMatches({ page: '' }, 'Homepage/CEO'), false);
});

test('o ?visita= do URL só aceita chaves com a forma das do servidor', () => {
    assert.equal(requestedTourKey('?visita=pagina-inicial'), 'pagina-inicial');
    assert.equal(requestedTourKey('?a=1&visita=processos-de-credito'), 'processos-de-credito');
    assert.equal(requestedTourKey(''), null);
    assert.equal(requestedTourKey('?visita=<script>'), null);
    assert.equal(requestedTourKey('?visita=a"b'), null);
});

test('um link da Mida abre a visita só se for exatamente o url de uma visita desta pessoa', () => {
    const tours = { 'pagina-inicial': { url: '/pagina-inicial?visita=pagina-inicial' } };
    assert.deepEqual(tourLink('/pagina-inicial?visita=pagina-inicial', origin, tours), { key: 'pagina-inicial', path: '/pagina-inicial?visita=pagina-inicial' });
    assert.equal(tourLink('/manual/processos-de-credito', origin, tours), null, 'link do artigo: link normal');
    // Revisão do #793: qualquer caminho local com ?visita= deixou de bastar.
    assert.equal(tourLink('/comissoes?visita=pagina-inicial', origin, tours), null, 'outra página com a chave');
    assert.equal(tourLink('/pagina-inicial?visita=pagina-inicial&x=1', origin, tours), null, 'url com mais parâmetros');
    assert.equal(tourLink('/processos?visita=processos-de-credito', origin, tours), null, 'visita que a pessoa não tem');
    assert.equal(tourLink('/pagina-inicial?visita=pagina-inicial', origin, undefined), null, 'sem visitas (flag desligado)');
    assert.equal(tourLink('https://evil.example/?visita=pagina-inicial', origin, tours), null);
    assert.equal(tourLink('//evil.example/?visita=pagina-inicial', origin, tours), null);
    assert.equal(tourLink('javascript:alert(1)//?visita=x', origin, tours), null);
});

test('o progresso local conta quando é da mesma versão ou mais recente que o do servidor', () => {
    assert.deepEqual(effectiveProgress(undefined, { version: 2, status: 'seen' }), { version: 2, status: 'seen' });
    assert.deepEqual(effectiveProgress({ version: 1, status: 'skipped' }, { version: 2, status: 'seen' }), { version: 2, status: 'seen' });
    assert.deepEqual(effectiveProgress({ version: 2, status: 'skipped' }, { version: 1, status: 'seen' }), { version: 2, status: 'skipped' });
    assert.equal(effectiveProgress(undefined, null), null);
    // Uma versão local antiga não esconde a versão nova da visita.
    assert.equal(shouldAutoStart(tour, effectiveProgress(undefined, { version: 2, status: 'seen' })), true);
    assert.equal(shouldAutoStart(tour, effectiveProgress(undefined, { version: 3, status: 'seen' })), false);
});

test('fechar a visita tira o ?visita= do URL e deixa o resto', () => {
    assert.equal(withoutTourParam('https://lf.example/processos?visita=processos-de-credito&x=1#topo'), '/processos?x=1#topo');
    assert.equal(withoutTourParam('https://lf.example/pagina-inicial?visita=pagina-inicial'), '/pagina-inicial');
});

test('o balão fica por baixo, por cima, ou preso ao fundo — e sempre dentro do ecrã', () => {
    const viewport = { width: 375, height: 667 };
    const balloon = { width: 360, height: 180 };
    const baixo = balloonPosition({ top: 100, left: 20, width: 100, height: 50, bottom: 150, right: 120 }, balloon, viewport);
    assert.equal(baixo.placement, 'bottom');
    assert.equal(baixo.width, 343, '375 menos 16 px de cada lado');
    assert.ok(baixo.left >= 16 && baixo.left + baixo.width <= 359);
    const cima = balloonPosition({ top: 500, left: 300, width: 60, height: 60, bottom: 560, right: 360 }, balloon, viewport);
    assert.equal(cima.placement, 'top');
    assert.ok(cima.top >= 16);
    const preso = balloonPosition({ top: -50, left: 0, width: 375, height: 800, bottom: 750, right: 375 }, balloon, viewport);
    assert.equal(preso.placement, 'docked');
    assert.ok(preso.top + balloon.height <= 667 - 16 + 0.5);
});
