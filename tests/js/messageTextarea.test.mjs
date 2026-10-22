// LF-100174 — as caixas de mensagem ao banco / ao cliente são maiores e
// redimensionáveis, e o histórico mostra o texto inteiro de um email de
// tamanho normal.
//
// Testa-se o componente partilhado (MessageTextarea + MessagePreview), que é
// onde o tamanho vive: se estas asserções passam, todas as caixas que o usam
// (SendToBanksModal, Comunicação com os Bancos, notas do processo, relatório
// para o cliente) têm 8 linhas por omissão, um mínimo de altura e resize-y.
//
// Correr: `node tests/js/messageTextarea.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { readFileSync, readdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const mod = await loadModule('Components/ProcessManagement/MessageTextarea.jsx');
const MessageTextarea = mod.default;
const { MessagePreview, messageTextareaClass, previewNeedsToggle, MESSAGE_ROWS, PREVIEW_CLAMP_CHARS } = mod;

const render = (el) => renderToStaticMarkup(el);

test('a caixa tem 8 linhas por omissão, altura mínima e redimensiona-se na vertical', () => {
    assert.strictEqual(MESSAGE_ROWS, 8);
    const html = render(React.createElement(MessageTextarea, { value: '', onChange: () => {} }));
    assert.match(html, /<textarea[^>]*rows="8"/);
    assert.match(html, /min-h-\[12rem\]/);
    assert.match(html, /\bresize-y\b/);
    assert.doesNotMatch(html, /resize-none/);
    assert.match(html, /\bw-full\b/);
});

test('rows e className passam por cima do padrão sem perder o mínimo', () => {
    const html = render(React.createElement(MessageTextarea, { rows: 12, className: 'mb-4', readOnly: true, value: 'x' }));
    assert.match(html, /rows="12"/);
    assert.match(html, /\bmb-4\b/);
    assert.match(html, /min-h-\[12rem\]/);
    assert.match(html, /readonly=""/i);
});

test('as duas variantes seguem os dois estilos que a página já tinha', () => {
    assert.match(messageTextareaClass('filled'), /bg-neutral-50 rounded-2xl/);
    assert.match(messageTextareaClass('outlined'), /rounded-lg border border-neutral-200/);
    // Uma variante desconhecida cai no padrão em vez de rebentar.
    assert.strictEqual(messageTextareaClass('nope'), messageTextareaClass('filled'));
});

test('um email de tamanho normal mostra-se inteiro, sem botão e sem clamp', () => {
    const text = 'Boa tarde,\n\nJunto envio a documentação do processo para simulação.\n\nCumprimentos';
    assert.ok(text.length <= PREVIEW_CLAMP_CHARS);
    assert.strictEqual(previewNeedsToggle(text), false);
    const html = render(React.createElement(MessagePreview, { text, className: 'text-xs' }));
    assert.match(html, /whitespace-pre-wrap/);
    assert.doesNotMatch(html, /line-clamp/);
    assert.doesNotMatch(html, /Ver tudo/);
    assert.ok(plain(html).includes('Junto envio a documentação'));
});

test('um email longo abre-se com "Ver tudo" e começa cortado a três linhas', () => {
    const text = 'Exmos. Senhores, '.repeat(30);
    assert.strictEqual(previewNeedsToggle(text), true);
    const html = render(React.createElement(MessagePreview, { text }));
    assert.match(html, /line-clamp-3/);
    assert.match(html, /Ver tudo/);
    assert.match(html, /<button[^>]*type="button"/);
});

test('sem texto não se desenha nada — os registos antigos não têm resumo', () => {
    assert.strictEqual(render(React.createElement(MessagePreview, { text: null })), '');
    assert.strictEqual(render(React.createElement(MessagePreview, { text: '' })), '');
    assert.strictEqual(previewNeedsToggle(undefined), false);
});

test('todo o body_preview que se desenha passa pelo MessagePreview — nenhum <p> cru com line-clamp', () => {
    // Guarda de fonte: o histórico de emails do processo (EmailLogCard em
    // Detail.jsx) mostrava o mesmo resumo de 1000 caracteres num <p
    // line-clamp-2> com o texto inteiro só no tooltip do rato.
    const jsRoot = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'resources', 'js');
    const files = [];
    const walk = (dir) => {
        for (const entry of readdirSync(dir, { withFileTypes: true })) {
            const full = join(dir, entry.name);
            if (entry.isDirectory()) walk(full);
            else if (/\.jsx?$/.test(entry.name)) files.push(full);
        }
    };
    walk(jsRoot);
    const offenders = [];
    let renders = 0;
    for (const file of files) {
        const src = readFileSync(file, 'utf8');
        if (!src.includes('body_preview')) continue;
        renders += (src.match(/<MessagePreview\b[^>]*\bbody_preview\b/g) || []).length;
        if (/<p\b[^>]*>\{[a-zA-Z_.]*body_preview\}<\/p>/.test(src)) offenders.push(file.slice(jsRoot.length + 1));
    }
    assert.deepStrictEqual(offenders, []);
    assert.ok(renders >= 2, `esperava o MessagePreview nas duas listas (bancos e histórico de emails), há ${renders}`);
});

// As caixas que o LF-100174 aumentou usam MESMO o componente: um `<textarea>`
// cru num destes ficheiros volta às 4 linhas sem que os testes acima deem por
// isso (o componente continuaria certo, só não estaria a ser usado). Âncora
// positiva primeiro: cada ficheiro tem de desenhar pelo menos um
// <MessageTextarea>; depois, nenhum `<textarea` cru — com uma única excepção
// conhecida, o campo «Notas sobre o processo» do formulário de edição em
// Detail.jsx (um campo de dados do processo, não uma mensagem).
test('as caixas de mensagem ao banco e ao cliente usam o MessageTextarea (nenhum textarea cru)', () => {
    const jsRoot = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'resources', 'js');
    const expected = {
        'Components/ProcessManagement/SendToBanksModal.jsx': { uses: 1, raw: 0 },
        'Components/ProcessManagement/BanksCommunicationCard.jsx': { uses: 1, raw: 0 },
        'Components/ProcessManagement/CancelReasonModal.jsx': { uses: 1, raw: 0 },
        // notas do processo, relatório para o cliente, rascunho da Mida
        'Pages/ProcessManagement/Detail.jsx': { uses: 3, raw: 1 },
    };
    for (const [rel, { uses, raw }] of Object.entries(expected)) {
        const src = readFileSync(join(jsRoot, rel), 'utf8');
        const used = (src.match(/<MessageTextarea\b/g) || []).length;
        assert.ok(used >= uses, `${rel}: esperava pelo menos ${uses} <MessageTextarea>, há ${used}`);
        const rawCount = (src.match(/<textarea\b/g) || []).length;
        assert.strictEqual(rawCount, raw, `${rel}: ${rawCount} <textarea> cru(s), esperava ${raw}`);
    }
});

console.log(`\n${passed} testes passaram.`);
