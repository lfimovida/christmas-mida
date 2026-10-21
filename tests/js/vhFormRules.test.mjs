// LF-100369 D7 — o simulador Vida Habitação valida TODOS os campos de uma vez
// e diz qual é o primeiro (para o foco). Antes: um toast de cada vez.
//
// Correr: `node tests/js/vhFormRules.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { validateVhForm, VH_MESSAGES } from '../../resources/js/lib/vhFormRules.js';
import { REQUIRED } from '../../resources/js/lib/vpFormRules.js';

const NOW = new Date(2026, 8, 28, 10, 0, 0);
const ok = { policyHolderNIF: '', spread: '1', euribor: '2.2', dataInicio: '2026-09-29', prazo: '30', projeccao: '10' };

test('formulário válido: sem erros', () => {
    const r = validateVhForm(ok, { now: NOW });
    assert.equal(r.isValid, true);
    assert.deepEqual(r.errors, {});
    assert.equal(r.first, null);
});

test('vazio: prazo e projeção de uma vez, o primeiro é o prazo', () => {
    const r = validateVhForm({ ...ok, prazo: '', projeccao: '' }, { now: NOW });
    assert.equal(r.isValid, false, 'âncora');
    assert.deepEqual(Object.keys(r.errors).sort(), ['prazo', 'projeccao']);
    assert.equal(r.errors.prazo, REQUIRED);
    assert.equal(r.first, 'prazo');
});

test('vários erros: todos devolvidos, primeiro pela ordem do ecrã', () => {
    const r = validateVhForm({ ...ok, spread: '3', euribor: '9', dataInicio: '2026-09-28', prazo: '' }, { now: NOW });
    assert.equal(r.errors.spread, VH_MESSAGES.spreadRange);
    assert.equal(r.errors.euribor, VH_MESSAGES.euriborRange);
    assert.equal(r.errors.dataInicio, VH_MESSAGES.dateNotFuture, 'hoje não serve: tem de ser amanhã');
    assert.equal(r.errors.prazo, REQUIRED);
    assert.equal(r.first, 'spread');
});

test('NIF inválido é o primeiro', () => {
    const r = validateVhForm({ ...ok, policyHolderNIF: '12345' }, { now: NOW });
    assert.ok(r.errors.policyHolderNIF, 'âncora: há erro no NIF');
    assert.equal(r.first, 'policyHolderNIF');
});

test('SimulatorVH desenha o erro de cada campo e já não tem os returns com toast', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Simulator/SimulatorVH.jsx', import.meta.url), 'utf8');
    for (const f of ['policyHolderNIF', 'spread', 'euribor', 'dataInicio', 'prazo', 'projeccao']) {
        assert.match(src, new RegExp(`errorMessage=\\{fieldErrors\\.${f}\\}`), f);
    }
    assert.match(src, /const validation = validateVhForm\(formData\);\s*setFieldErrors\(validation\.errors\);/);
    assert.doesNotMatch(src, /description: 'Por favor, preencha o campo Prazo\.'/);
});

// LF-100369 D4 — saída do painel de erro de um simulador público.
import { simulatorFailureContact } from '../../resources/js/lib/simulatorFailureContact.js';
test('D4: público sem consultor → «Fale connosco» de /sobre; com microsite → o formulário do consultor; interno → nada', () => {
    const site = simulatorFailureContact({ isPublic: true, consultor: null, aboutUrl: '/sobre' });
    assert.equal(site.href, '/sobre#contact', 'âncora');
    const micro = simulatorFailureContact({ isPublic: true, consultor: { slug: 'ana-silva', name: 'Ana Silva' }, aboutUrl: '/sobre' });
    assert.equal(micro.href, '/consultor/ana-silva#contacto');
    assert.match(micro.label, /Ana Silva/);
    assert.equal(simulatorFailureContact({ isPublic: false, consultor: null, aboutUrl: '/sobre' }), null);
});
