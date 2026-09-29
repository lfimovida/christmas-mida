// LF-100372 — uma caixa que a plataforma deixou de conseguir ler (palavra-passe
// recusada, ou ilegível depois da rotação da APP_KEY) mostra na caixa
// inteligente a faixa «Volte a ligar a sua caixa de email». Nunca em silêncio.
//
// Correr: `node tests/js/processEmailReconnectBanner.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const ReconnectBanner = (await loadModule('Components/ProcessEmail/ReconnectBanner.jsx')).default;
const render = (mailbox) => renderToStaticMarkup(React.createElement(ReconnectBanner, { mailbox }));

test('caixa parada: a faixa aparece, como alerta, com o motivo', () => {
    const html = render({ needs_reconnect: true, reconnect_reason: 'A palavra-passe guardada deixou de poder ser lida pela plataforma (mudança de chave de cifra).' });
    assert.match(html, /role="alert"/);
    assert.match(html, /Volte a ligar a sua caixa de email/);
    assert.match(html, /mudança de chave de cifra/);
});

test('caixa a funcionar: nada', () => {
    assert.strictEqual(render({ needs_reconnect: false }), '');
    assert.strictEqual(render(null), '');
});

console.log(`\n${passed} testes passaram`);
