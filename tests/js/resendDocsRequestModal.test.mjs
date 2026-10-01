// LF-100450 — o modal do reenvio do pedido de documentos. Por omissão a opção
// é «Reenviar apenas» (a etapa não muda); devolver o processo diz a consequência.
//
// Correr: `node tests/js/resendDocsRequestModal.test.mjs`.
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

const mod = await loadModule('Components/ProcessManagement/ResendDocsRequestModal.jsx');
const Modal = mod.default;
const render = (props) =>
    renderToStaticMarkup(
        React.createElement(Modal, { open: true, stage: 'Simulação de Bancos Enviada', onConfirm: () => {}, onClose: () => {}, ...props }),
    );

test('fechado não desenha nada', () => {
    assert.strictEqual(render({ open: false }), '');
});

test('as duas opções existem, com o texto pedido, e a etapa atual é nomeada', () => {
    const html = render({});
    assert.ok(html.includes('Reenviar apenas'));
    assert.ok(html.includes('Reenviar e devolver o processo a Documentos requisitados'));
    assert.ok(html.includes('Simulação de Bancos Enviada'));
    assert.match(html, /recomeça/); // a consequência está dita
});

test('a opção por omissão é «Reenviar apenas»', () => {
    const html = render({});
    const radios = html.match(/<input[^>]*type="radio"[^>]*>/g);
    assert.strictEqual(radios.length, 2);
    assert.match(radios[0], /checked/);
    assert.doesNotMatch(radios[1], /checked/);
});

console.log(`${passed} ok`);
