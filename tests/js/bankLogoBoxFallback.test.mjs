// LF-1103 — «ao editar um banco, o logo não aparece» (imagem partida).
//
// A caixa do logo no formulário de edição (BankLogoBox) segue o mesmo padrão
// guardado do BankCard: a <img> fica escondida até carregar mesmo (onLoad), e
// até lá — ou para sempre, se o ficheiro não existir — mostra-se a marca da
// lista KNOWN_BRANDS, o nome do banco, ou «Sem foto». No primeiro render (o do
// servidor/SSR, igual ao do browser antes do onLoad) a imagem ainda não
// carregou: é aí que o ícone partido aparecia.
//
//   node --test tests/js/bankLogoBoxFallback.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadPageModule } from './renderPage.mjs';

const { BankLogoBox } = await loadPageModule('BancosMutuantes/Index.jsx');
const render = (props) => renderToStaticMarkup(React.createElement(BankLogoBox, props));

test('com um logo que ainda não carregou, a <img> está escondida e a marca aparece', () => {
    const html = render({ src: '/img/bancos/uci.png', name: 'UCI' });
    // Âncora positiva: a <img> existe (é ela que dispara o onLoad) e a marca desenha-se.
    assert.match(html, /<img[^>]*src="\/img\/bancos\/uci\.png"/);
    assert.match(html, />UCI</);
    assert.match(html, /<img[^>]*class="hidden"/);
});

test('um banco fora da lista de marcas mostra o nome enquanto o logo não carrega', () => {
    const html = render({ src: '/storage/logos/x.png', name: 'Banco Exemplo Lda' });
    assert.match(html, /Banco Exemplo Lda<\/span>/);
    assert.match(html, /<img[^>]*class="hidden"/);
});

test('sem logo e sem nome, «Sem foto» e nenhuma <img>', () => {
    const html = render({ src: null, name: '' });
    assert.match(html, /Sem foto/);
    assert.doesNotMatch(html, /<img/);
});
