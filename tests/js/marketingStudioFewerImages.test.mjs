// LF-101156 — o histórico do Estúdio diz «Foram geradas N de M imagens» quando
// ficaram menos imagens do que as pedidas (segunda via com MAX_N=1, ou um
// modelo que devolve menos); nada quando vieram todas, ou o pedido não acabou.
//
// Correr: `node tests/js/marketingStudioFewerImages.test.mjs`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadComponent, renderPage } from './renderPage.mjs';

const Estudio = await loadComponent('Pages/Marketing/Estudio.jsx');

const image = (index) => ({ index, url: `/estudio/1/ficheiro/${index}`, download_url: `/estudio/1/ficheiro/${index}?download=1`, filename: `lf-estudio-1-${index + 1}.png` });
const item = (over) => ({
    id: 1, status: 'completed', format: 'post', format_label: 'Post', variations: 4, include_mida: false, house: null,
    prompt: 'Post de outono', author: null, created_at: '2026-11-24T10:00:00Z', ai_mark: 'Gerado por IA', error: null, images: [], ...over,
});
const render = (history) => renderPage(Estudio, {
    auth: { user: { id: 1, name: 'Teste', roles: ['CEO'] } }, available: true, formats: [{ key: 'post', label: 'Post' }],
    maxVariations: 4, houses: [], quota: { monthly: 40, used: 1 }, history,
});

test('1 de 4 imagens: o histórico diz quantas vieram e o que conta', () => {
    const html = render([item({ images: [image(0)] })]);
    assert.ok(html.includes('data-testid="studio-fewer-images"'), 'falta o aviso');
    assert.match(html, /Foram geradas (<!-- -->)?1(<!-- -->)? de (<!-- -->)?4(<!-- -->)? imagens/);
    assert.ok(html.includes('A quota e o custo contam só as imagens guardadas.'));
});

test('todas as imagens, um pedido pendente ou falhado: sem aviso', () => {
    for (const history of [
        [item({ images: [0, 1, 2, 3].map(image) })],
        [item({ variations: 1, images: [image(0)] })],
        [item({ status: 'pending', images: [] })],
        [item({ status: 'failed', error: 'O serviço de imagens não devolveu imagens.', images: [] })],
    ]) {
        assert.ok(!render(history).includes('studio-fewer-images'), JSON.stringify(history[0].status));
    }
});
