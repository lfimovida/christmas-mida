// LF-100178 — o modal do motivo de cancelamento/descontinuação (texto que
// segue no email ao cliente) usa o MessageTextarea do LF-100174, mas em
// tamanho modesto: é uma frase, não um email. Quatro linhas, redimensionável,
// chão próprio (não o de 12rem das caixas de mensagem) e modal max-w-2xl.
//
// Correr: `node tests/js/cancelReasonModal.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const mod = await loadModule('Components/ProcessManagement/CancelReasonModal.jsx', { stubModal: true });
const CancelReasonModal = mod.default;
const { CANCEL_REASON_ROWS, CANCEL_REASON_MIN_HEIGHT_CLASS } = mod;
const shared = await loadModule('Components/ProcessManagement/MessageTextarea.jsx');

const render = (props) =>
    renderToStaticMarkup(
        React.createElement(CancelReasonModal, {
            open: true,
            value: '',
            onChange: () => {},
            onConfirm: () => {},
            onClose: () => {},
            ...props,
        }),
    );

test('quatro linhas, redimensionável, e o chão é o da frase — não o de 12rem', () => {
    assert.strictEqual(CANCEL_REASON_ROWS, 4);
    assert.notStrictEqual(CANCEL_REASON_MIN_HEIGHT_CLASS, shared.MESSAGE_MIN_HEIGHT_CLASS);
    const html = render({});
    assert.match(html, /<textarea[^>]*rows="4"/);
    assert.match(html, /\bresize-y\b/);
    assert.doesNotMatch(html, /resize-none/);
    assert.ok(html.includes(CANCEL_REASON_MIN_HEIGHT_CLASS));
    assert.ok(!html.includes(shared.MESSAGE_MIN_HEIGHT_CLASS), 'não pode levar os dois min-h ao mesmo tempo');
    assert.match(html, /rounded-lg border border-neutral-200/); // variante outlined
});

test('o modal alarga para max-w-2xl e mantém o aviso de que o texto vai ao cliente', () => {
    const html = render({ status: 'Descontinuado' });
    assert.match(html, /max-w-2xl/);
    assert.doesNotMatch(html, /max-w-lg/);
    assert.ok(plain(html).includes('Motivo para descontinuar o processo'));
    assert.ok(plain(html).includes('será enviado por email ao cliente'));
});

test('fechado não desenha nada', () => {
    assert.strictEqual(render({ open: false }), '');
});

test('o chão por omissão do MessageTextarea não mudou com o parâmetro novo', () => {
    assert.strictEqual(shared.MESSAGE_MIN_HEIGHT_CLASS, 'min-h-[12rem]');
    assert.match(shared.messageTextareaClass('filled'), /min-h-\[12rem\]/);
    const custom = shared.messageTextareaClass('outlined', 'mb-4', 'min-h-[6.5rem]');
    assert.match(custom, /min-h-\[6\.5rem\]/);
    assert.doesNotMatch(custom, /min-h-\[12rem\]/);
});

console.log(`\n${passed} testes passaram.`);
