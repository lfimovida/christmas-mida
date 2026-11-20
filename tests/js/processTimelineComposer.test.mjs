// LF-1469 — a caixa «Comunicação do processo» é o único sítio onde se escreve:
// os três botões («Criar nota», «Enviar WhatsApp», «Enviar email»), os cinco
// filtros (Tudo · Notas · WhatsApp · Emails · Automáticos) e o botão solto
// «Enviar email ao cliente» fora do detalhe com a timeline ligada.
//
// Renderiza o componente a sério (react-dom/server, sem browser) e não só a
// lógica pura: é o componente que decide que botões aparecem (lição
// lf-tests-that-protect-nothing — cada ausência tem a sua âncora positiva).
//
//   node --test tests/js/processTimelineComposer.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule, plain } from './renderPage.mjs';
import { CHIPS, buildParams, DEFAULT_FILTERS, replySubject, visibleChips } from '../../resources/js/lib/processTimeline.js';

const mod = await loadModule('Components/ProcessManagement/ProcessTimeline.jsx');
const { ComposerButtons, FilterChips } = mod;
const ProcessTimeline = mod.default;
const html = (C, props) => renderToStaticMarkup(React.createElement(C, props));
const buttons = (markup) => [...markup.matchAll(/<button[^>]*>([\s\S]*?)<\/button>/g)].map((m) => plain(m[1]));

test('os três botões de criar, com os nomes da decisão 1, por esta ordem', () => {
    const out = html(ComposerButtons, { canWrite: true, canEmailClient: true, whatsappOk: true });
    assert.deepEqual(buttons(out), ['Criar nota', 'Enviar WhatsApp', 'Enviar email', 'Chamada Zoom em breve', 'Relatório Zoom em breve']);
    // Os nomes antigos, que não se percebiam, saíram.
    assert.doesNotMatch(plain(out), /WhatsApp ao cliente|^Nota$/);
});

test('sem poder escrever ao cliente fica só a nota e o WhatsApp; sem nada, nenhum botão', () => {
    assert.deepEqual(buttons(html(ComposerButtons, { canWrite: true, canEmailClient: false, whatsappOk: true })), ['Criar nota', 'Enviar WhatsApp']);
    // Quem só pode escrever ao cliente por email (sem notas) vê o «Enviar email».
    assert.deepEqual(buttons(html(ComposerButtons, { canWrite: false, canEmailClient: true })), ['Enviar email', 'Chamada Zoom em breve', 'Relatório Zoom em breve']);
    assert.equal(html(ComposerButtons, { canWrite: false, canEmailClient: false }), '');
});

test('os documentos assinados por validar contam ao lado do «Enviar email»', () => {
    const out = plain(html(ComposerButtons, { canWrite: true, canEmailClient: true, whatsappOk: true, pendingSigned: 2 }));
    assert.match(out, /Enviar email 2 documentos assinados por validar/);
});

test('a caixa inteira desenha os três botões dentro de «Comunicação do processo»', () => {
    const out = html(ProcessTimeline, {
        proposalId: 7,
        canAddNote: true,
        canEmailClient: true,
        whatsappMeta: { reply_state: 'ok' },
        renderNoteComposer: () => null,
    });
    // Âncora positiva: é a caixa da comunicação, e o grupo dos botões está nela.
    assert.match(out, /Comunicação do processo/);
    const group = out.match(/data-testid="tl-composer-buttons"[\s\S]*?<\/div>/);
    assert.ok(group, 'o grupo dos botões está na caixa');
    assert.deepEqual(buttons(group[0]), ['Criar nota', 'Enviar WhatsApp', 'Enviar email', 'Chamada Zoom em breve', 'Relatório Zoom em breve']);
    // O botão solto antigo não vive aqui.
    assert.doesNotMatch(plain(out), /Enviar email ao cliente/);
});

test('os filtros são Tudo · Notas · WhatsApp · Emails · Automáticos, com as contagens somadas', () => {
    const counts = { note: 2, whatsapp: 1, email: 3, client_email: 4, client_reply: 1, platform: 5 };
    const sources = ['note', 'whatsapp', 'email', 'client_email', 'client_reply', 'platform'].map((key) => ({ key }));
    const chips = visibleChips(null, sources, counts);
    const out = html(FilterChips, { chips, total: 16, active: 'email', onPick() {} });
    assert.deepEqual(buttons(out), ['Tudo 16', 'Notas 2', 'WhatsApp 1', 'Emails 8', 'Automáticos 5']);
    assert.match(out, /aria-selected="true"[^>]*>[\s\S]*?Emails/);
    assert.doesNotMatch(plain(out), /Enviados pela plataforma/);
});

test('sem os fios da caixa (consultor) o filtro «Emails» fica, com os emails ao cliente', () => {
    const sources = ['note', 'whatsapp', 'client_email', 'client_reply', 'platform'].map((key) => ({ key }));
    const chips = visibleChips(null, sources, { client_email: 2, email: 9 });
    const email = chips.find((c) => c.key === 'email');
    assert.deepEqual(email.sources, ['client_email', 'client_reply']);
    assert.equal(email.count, 2, 'a contagem da caixa (que ele não vê) não entra');
    // Os filtros que o servidor manda ganham aos calculados.
    const server = visibleChips([{ key: 'note', label: 'Notas', sources: ['note'] }], sources, { note: 1 });
    assert.deepEqual(server.map((c) => [c.key, c.count]), [['note', 1]]);
});

test('«Emails» pede ao servidor as três fontes; «Automáticos» a da plataforma e a do robô dos portais', () => {
    assert.deepEqual(CHIPS.map((c) => c.label), ['Notas', 'WhatsApp', 'Emails', 'Automáticos']);
    assert.deepEqual(buildParams({ ...DEFAULT_FILTERS, source: 'email' }).sources, ['email', 'client_email', 'client_reply']);
    assert.deepEqual(buildParams({ ...DEFAULT_FILTERS, source: 'platform' }).sources, ['platform', 'portal_robot']);
});

test('«Responder» a um email ao cliente preenche «Re: assunto» sem empilhar', () => {
    assert.equal(replySubject('Processo nº 7 — Abertura de conta'), 'Re: Processo nº 7 — Abertura de conta');
    assert.equal(replySubject('RE: Processo nº 7'), 'RE: Processo nº 7');
    assert.equal(replySubject(''), '');
});

test('com a timeline ligada o detalhe já não desenha o botão solto «Enviar email ao cliente»', () => {
    const detail = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    // Âncora positiva: o ramo da timeline existe e passa a permissão à caixa.
    const branch = detail.match(/\{timelineEnabled && !proposal\?\.is_mock \? \(([\s\S]*?)\) : \(/);
    assert.ok(branch, 'o ramo da timeline do detalhe');
    assert.match(branch[1], /<ProcessTimeline[\s\S]*canEmailClient=\{!!effectivePermissions\.canSendClientEmail\}/);
    // E nele já não há o painel solto.
    assert.doesNotMatch(branch[1], /<ClientEmailPanel/);
    // O painel só resta no cartão das notas (timeline desligada).
    assert.equal([...detail.matchAll(/<ClientEmailPanel /g)].length, 1);
});

// LF-1478 (fase 1)
test('«Chamada Zoom» e «Relatório Zoom» levam a etiqueta «em breve» e só aparecem a quem vê «Enviar email»', () => {
    const on = html(ComposerButtons, { canWrite: true, canEmailClient: true, whatsappOk: true });
    assert.match(plain(on), /Enviar email Chamada Zoom em breve Relatório Zoom em breve/);
    const off = plain(html(ComposerButtons, { canWrite: true, canEmailClient: false, whatsappOk: true }));
    assert.doesNotMatch(off, /Zoom|em breve/);
});

test('o pedido Zoom pergunta antes de registar, sem texto para o cliente', () => {
    const out = plain(html(ComposerButtons, { canWrite: true, canEmailClient: true, zoomAsk: 'call' }));
    assert.match(out, /Funcionalidade em preparação\. Registar o pedido na timeline\?/);
    assert.doesNotMatch(plain(html(ComposerButtons, { canWrite: true, canEmailClient: true })), /Funcionalidade em preparação/);
});

// LF-101044 (t34 17/11): a contagem dos filtros inativos é texto pequeno (12 px):
// precisa de 4,5:1 sobre o branco e sobre o hover. neutral-400 dava 2,48:1.
test('FilterChips: contagem inativa com contraste ≥ 4,5:1 (branco e hover)', async () => {
    const { legacy } = await import(new URL('../../design-tokens.js', import.meta.url).href);
    const out = html(FilterChips, { chips: [{ key: 'email', label: 'Email', count: 3 }], total: 3, active: 'all', onPick() {} });
    const shade = out.match(/Email<span class="text-neutral-(\d+)">3<\/span>/)?.[1];
    assert.ok(shade, 'premissa: a contagem do chip inativo foi encontrada');
    const lum = (hex) => {
        const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    const fg = legacy.neutral[shade];
    for (const bg of [legacy.white, legacy.neutral[50]]) {
        assert.ok(ratio(fg, bg) >= 4.5, `neutral-${shade} ${fg} sobre ${bg} = ${ratio(fg, bg).toFixed(2)}:1`);
    }
});

// LF-101044 (t34 17/11): o mesmo para todo o texto da timeline (canal, telefone
// do WhatsApp, dia, contagens: 11-12 px). neutral-400 só em ícones decorativos.
test('ProcessTimeline: nenhum texto em neutral-400 (2,48:1); só ícones aria-hidden', () => {
    const src = readFileSync(new URL('../../resources/js/Components/ProcessManagement/ProcessTimeline.jsx', import.meta.url), 'utf8');
    const lines = src.split('\n').map((l, i) => [i + 1, l]).filter(([, l]) => /\btext-neutral-400\b/.test(l));
    const text = lines.filter(([, l]) => !/aria-hidden="true"/.test(l)).map(([n]) => `linha ${n}`);
    assert.deepEqual(text, []);
});
