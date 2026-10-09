// LF-100372 — uma caixa que a plataforma deixou de conseguir ler (palavra-passe
// recusada, ou ilegível depois da rotação da APP_KEY) mostra na caixa
// inteligente a faixa «Volta a ligar a tua caixa de email». Nunca em silêncio.
//
// Correr: `node tests/js/processEmailReconnectBanner.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule, loadPage, renderPage } from './renderPage.mjs';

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
    assert.match(html, /Volta a ligar a tua caixa de email/);
    assert.match(html, /mudança de chave de cifra/);
});

test('caixa a funcionar: nada', () => {
    assert.strictEqual(render({ needs_reconnect: false }), '');
    assert.strictEqual(render(null), '');
});

// A página: a faixa está MESMO na caixa inteligente, por cima do painel, e o
// campo da palavra-passe já vem aberto (revisão J — o componente sozinho não
// provava que a página o desenha).
const Inbox = await loadPage('ProcessEmail/Inbox.jsx');
const pageHtml = (mailbox) => renderPage(Inbox, {
    auth: { user: { name: 'Gestora Teste', roles: [] } },
    mailbox: { connected: true, email: 'gc@lfimovida.pt', status: 'active', imap_host: 'mail.lfimovida.pt', ...mailbox },
    // LF-100454: a página Email passou a ser a caixa inteira.
    emails: { data: [], current_page: 1, last_page: 1, total: 0, prev_url: null, next_url: null },
    selected: null, filters: { pasta: 'todos', q: '' }, unread: 0,
    send: { allowed: true, reason: null, from: 'gc@lfimovida.pt' },
});

test('na página: caixa parada mostra a faixa e abre o campo da palavra-passe', () => {
    const html = pageHtml({ status: 'auth_failed', needs_reconnect: true, reconnect_reason: 'O servidor de email recusou a palavra-passe guardada (foi mudada ou expirou).' });
    assert.match(html, /role="alert"[^>]*>.*Volta a ligar a tua caixa de email/s);
    assert.match(html, /type="password"/);
    assert.ok(html.indexOf('Volta a ligar') < html.indexOf('A tua caixa de email'), 'a faixa vem antes do painel');
});

test('na página: caixa a funcionar não tem faixa nem campo aberto', () => {
    const html = pageHtml({ needs_reconnect: false });
    assert.doesNotMatch(html, /Volta a ligar a tua caixa de email/);
    assert.doesNotMatch(html, /type="password"/);
});

console.log(`\n${passed} testes passaram`);
