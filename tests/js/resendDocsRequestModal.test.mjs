// LF-100450 — o modal do reenvio do pedido de documentos. Por omissão a opção
// é «Reenviar apenas» (a etapa não muda); devolver o processo diz a consequência.
//
// Correr: `node tests/js/resendDocsRequestModal.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { readFileSync } from 'node:fs';
import { loadModule } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const mod = await loadModule('Components/ProcessManagement/ResendDocsRequestModal.jsx', { stubModal: true });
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

// A ligação botão -> modal vive no Detail.jsx. Mutação apanhada: trocar o
// onResendClick para devolver sempre (o incidente da prod, vindo da UI).
test('Detail.jsx: o botão só abre a pergunta quando o servidor a pede, e nunca devolve sozinho', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(src, /const onResendClick = \(\) => \(resendAsksStage \? setResendChoiceOpen\(true\) : handleResendDocsRequest\(false\)\);/);
    assert.match(src, /onClick=\{onResendClick\}/);
    assert.match(src, /onConfirm=\{handleResendDocsRequest\}/);
    assert.match(src, /return_to_docs_requested: returnToDocsRequested === true/);
    // LF-100484: o banner de reparação (#545) devolve por ação explícita do
    // utilizador. Só ali: uma única chamada com `true`, dentro do modal aberto
    // por `repairOpen`, que o botão do banner abre; o modal normal nunca devolve
    // sozinho (o onConfirm dele recebe a escolha do utilizador, o botão cai em false).
    const calls = src.match(/handleResendDocsRequest\(true\)/g) || [];
    assert.strictEqual(calls.length, 1);
    const at = src.indexOf('handleResendDocsRequest(true)');
    const open = src.lastIndexOf('<ResendDocsRequestModal', at);
    const close = src.indexOf('/>', at);
    const block = src.slice(open, close);
    assert.match(block, /open=\{repairOpen\}/);
    assert.doesNotMatch(block, /resendChoiceOpen/);
    assert.match(src, /onClick=\{\(\) => setRepairOpen\(true\)\}/);
});

// LF-100493: a opção «também devolver» só aparece quando o SERVIDOR a pergunta
// (resend_asks_stage, que já exclui o que a plataforma recusa a partir da fase do
// banco). O cliente não decide por si: sem recalcular a pergunta no JSX, e sem
// «Reenviar e devolver» fora do modal e do banner de reparação.
test('Detail.jsx: resendAsksStage vem só da prop do servidor, sem predicado próprio', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    assert.match(src, /resendAsksStage=\{!!docsRequest\.resend_asks_stage\}/);
    assert.strictEqual((src.match(/resendAsksStage=\{/g) || []).length, 1);
    // Sem pergunta, o botão reenvia sem devolver (o modal nunca abre).
    assert.match(src, /resendAsksStage \? setResendChoiceOpen\(true\) : handleResendDocsRequest\(false\)/);
});

console.log(`${passed} ok`);
