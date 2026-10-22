// LOW-2 (revisão do #337) — as dicas do formulário público do Vida Pleno:
// o capital mínimo do produto e os limites de idade. O `ageLimits` chegava do
// controlador e NUNCA era desenhado, e o teste que existia só provava que a
// prop saía do controlador — por isso apagar `ageLimits={ageLimits}` (ou o
// bloco inteiro) deixava a suite verde. Aqui renderiza-se a página a sério e
// lê-se o que o visitante vê.
//
//   node --test tests/js/vpFormHints.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const Page = await loadPage('Simulate/Index.jsx');

/** Props do /publico/simular/vida-pleno (SimulateController::vpPublic). */
const vpProps = (overrides = {}) => ({
    title: 'Simular VP',
    type: 'vp',
    isPublic: true,
    paymentSplittings: [{ id: 1, name: 'Mensal', rv_code: 77 }],
    paymentOptions: [{ id: 1, name: 'Débito Directo', rv_code: 68 }],
    coverages: [
        { name: 'Morte', mandatory: true, rv_code: 0 },
        { name: 'Invalidez Absoluta e Definitiva', mandatory: true, rv_code: 3 },
    ],
    minCapital: 120000,
    ageLimits: { min: 18, max: 70 },
    ...overrides,
});

test('a página pública do Vida Pleno diz os limites de idade debaixo da data de nascimento', () => {
    const html = plain(renderPage(Page, vpProps()));

    assert.match(html, /Data de nascimento da 1.ª Pessoa Segura\s*Idade entre 18 e 70 anos/);
});

test('a página pública do Vida Pleno diz o capital mínimo', () => {
    const html = plain(renderPage(Page, vpProps()));

    assert.match(html, /Mínimo: 120[\s .]?000 €/);
});

test('os limites vêm das props, não estão escritos no componente', () => {
    const html = plain(renderPage(Page, vpProps({ ageLimits: { min: 21, max: 64 }, minCapital: 95000 })));

    assert.match(html, /Idade entre 21 e 64 anos/);
    assert.match(html, /Mínimo: 95[\s .]?000 €/);
    assert.doesNotMatch(html, /Idade entre 18 e 70 anos/);
});

test('o formulário do staff diz a idade mas não o capital mínimo', () => {
    // Desde 22/09/2026 (decisão do André) os limites de IDADE valem também no
    // simulador interno — e quem cota tem de os ler ANTES de submeter, que é o
    // ponto de barrar na simulação em vez de na emissão. O capital mínimo é
    // que continua a ser só do público: no interno quem ajusta é a seguradora.
    const html = plain(renderPage(Page, vpProps({ isPublic: false, minCapital: null })));

    assert.match(html, /Idade entre 18 e 70 anos/);
    assert.doesNotMatch(html, /Mínimo:/);
});

test('sem props nenhumas não se afirma um limite que o servidor não aplica', () => {
    const html = plain(renderPage(Page, vpProps({ isPublic: false, minCapital: null, ageLimits: null })));

    assert.doesNotMatch(html, /Idade entre/);
    assert.doesNotMatch(html, /Mínimo:/);
});

test('o simulador de Acidentes Pessoais continua a dizer os seus limites de idade', () => {
    const html = plain(renderPage(Page, {
        title: 'Simular Acidentes Pessoais',
        type: 'personal-accidents',
        isPublic: true,
        ageLimits: { min: 18, max: 70 },
    }));

    assert.match(html, /Idade entre 18 e 70 anos/);
});
