// LF-100578 — o resumo do dia da MIDA («Resumir os emails deste dia») na
// timeline do processo. Só existia no antigo «Email do processo»; com
// PROCESS_TIMELINE_ENABLED ligado (o padrão) ficava inalcançável.
//
// Monta o ProcessTimeline inteiro (reactHarness, sem DOM) e prova:
//   - num dia com um email da caixa e a IA ligada, o botão aparece, o clique
//     pede o resumo DESSE dia, e o resumo devolvido aparece sem recarregar;
//   - um resumo guardado aparece com o aviso «Gerado por IA»;
//   - sem contexto de email (cargo sem acesso ao email do processo) nada aparece;
//   - num dia só com outras fontes (nota, email ao cliente) não aparece.
//
//   node --test tests/js/processTimelineDaySummary.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { realpathSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources/js');

// O Modal verdadeiro usa o Headless UI (portais, DOM). O duplo só diz se está aberto.
const MODAL_STUB = `import React from 'react';
export default function Modal({ show, children }) { return show ? React.createElement('dialog', null, children) : null; }`;
// O axios: cada pedido fica gravado; as respostas vêm de globalThis.__tl.
const AXIOS_STUB = `const t = () => globalThis.__tl;
export default {
    async get(url, opts = {}) { t().calls.push({ url, params: opts.params || {} }); return { data: t().respond(url, opts.params || {}) }; },
    async post(url, body) { t().calls.push({ url, body }); return { data: t().respondPost ? t().respondPost(url, body) : {} }; },
};`;
const INERTIA_STUB = `export const router = { post() {}, reload() {}, get() {}, visit() {} };
export const usePage = () => ({ props: { auth: { user: { id: 1 } } } });
export const Link = ({ children }) => children ?? null;`;

async function load() {
    const dir = realpathSync(bundleDir('tl-day-summary-'));
    const stubs = { modal: 'modal-stub.js', axios: 'axios-stub.js', inertia: 'inertia-stub.js' };
    writeFileSync(join(dir, stubs.modal), MODAL_STUB);
    writeFileSync(join(dir, stubs.axios), AXIOS_STUB);
    writeFileSync(join(dir, stubs.inertia), INERTIA_STUB);
    const out = join(dir, 'bundle.mjs');
    await build({
        entryPoints: [join(jsRoot, 'Components/ProcessManagement/ProcessTimeline.jsx')],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
        mainFields: ['module', 'main'],
        alias: {
            '@': jsRoot,
            '@/Components/Modal': join(dir, stubs.modal),
            axios: join(dir, stubs.axios),
            '@inertiajs/react': join(dir, stubs.inertia),
        },
        loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
    });
    return import(pathToFileURL(out).href);
}


const memory = new Map();
globalThis.localStorage = { getItem: (k) => memory.get(k) ?? null, setItem: (k, v) => memory.set(k, String(v)), removeItem: (k) => memory.delete(k) };
globalThis.window = globalThis;
globalThis.location = { hash: '' };
globalThis.dispatchEvent = () => true;
globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
globalThis.route = (name) => `/__route__/${name}`;

const base = (key, source, day) => ({
    key, id: Number(key.split(':')[1]), source, direction: 'in',
    at: `${day}T09:30:00+01:00`, at_formatted: '09:30', day,
    author: { name: 'Banco BPI', role: 'Banco', kind: 'bank' }, title: 'Assunto', preview: 'Olá', body: 'Olá',
    recipients: [], attachments: [], status: null, channel: null, meta: {},
});
const MAILBOX = base('email:31', 'email', '2026-10-28');
MAILBOX.meta = { purged: false, can_reply: false, cc: [], from_email: 'gestor@bpi.test' };
const NOTE = base('note:5', 'note', '2026-10-27');
const CLIENT = base('client_email:9', 'client_email', '2026-10-26');
CLIENT.meta = { subject: 'x', links: [], attachments_count: 0, attachment_names: [], can_validate: false, can_reply: false };
const SOURCES = ['note', 'whatsapp', 'email', 'client_email', 'client_reply', 'platform'];
const EMAIL_CTX = (over = {}) => ({
    ai_enabled: true, ai_notice: 'Vai ao serviço de IA.', summaries: {}, unread: 0,
    mailbox: { connected: true }, send: { allowed: false }, document_categories: [], holders: [], suggested_recipients: [], token: '[LF-1]',
    ...over,
});

let scenario = {};
globalThis.__tl = {
    calls: [],
    respond(url) {
        return {
            items: [MAILBOX, NOTE, CLIENT],
            next_cursor: null,
            counts: Object.fromEntries(SOURCES.map((s) => [s, 1])),
            sources: SOURCES.map((key) => ({ key, label: key })),
            chips: [],
            people: [], email: scenario.email, candidates: [], withdrawn: false,
        };
    },
    respondPost(url, body) {
        // LF-100609 — the server answers with the same day payload the timeline reads on load.
        if (url.includes('process.email.summarize')) return { day: body.day, status: 'completed', text: 'O BPI pediu o IRS de 2025.', previous: null, coverage: { total: 2, selected: 2, failed: 0, over_limit: 0, partial: false, batches: 1 }, missing: [], stale: false };
        return {};
    },
};

const { default: ProcessTimeline } = await load();

function findAll(node, pred, acc = []) {
    for (const child of node.children ?? []) {
        if (pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
}
const textOf = (node) => (node.text !== undefined ? String(node.text) : (node.children ?? []).map(textOf).join('')).replace(/\s+/g, ' ').trim();
const button = (tree, label) => findAll(tree, (n) => n.type === 'button' && textOf(n) === label);
const section = (tree, label) => findAll(tree, (n) => n.type === 'section' && n.props['aria-label'] === label)[0];
const flush = () => act(async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setTimeout(r, 0)); });

async function mount(email) {
    memory.clear();
    scenario = { email };
    globalThis.__tl.calls = [];
    const tree = render(React.createElement(ProcessTimeline, { proposalId: 7, userId: 1 }));
    await flush();
    return tree;
}

test('um dia com email da caixa: «Resumir os emails deste dia» pede o resumo desse dia e mostra-o', async () => {
    const tree = await mount(EMAIL_CTX());
    // Âncora: as três entradas estão desenhadas.
    assert.ok(section(tree, '28-10-2026') && section(tree, '27-10-2026') && section(tree, '26-10-2026'));
    const buttons = button(tree, 'Resumir os emails deste dia');
    assert.equal(buttons.length, 1, 'só o dia do email da caixa tem o botão');
    assert.equal(findAll(section(tree, '28-10-2026'), (n) => n === buttons[0]).length, 1, 'e é o dia 28');

    await act(async () => { await buttons[0].props.onClick(); });
    await flush();

    const post = globalThis.__tl.calls.find((c) => c.url.includes('process.email.summarize'));
    assert.ok(post, 'pediu o resumo');
    assert.deepEqual(post.body, { day: '2026-10-28' });
    const day = textOf(section(tree, '28-10-2026'));
    assert.match(day, /Resumo do dia da MIDA/);
    assert.match(day, /O BPI pediu o IRS de 2025\./);
    assert.match(day, /Gerado por IA — não validado/);
    // LF-100609 — the count shows right after the click, not only after a reload.
    assert.match(day, /2 emails analisados\./);
    assert.equal(button(tree, 'Resumir os emails deste dia').length, 0, 'o botão sai depois do resumo');
});

test('um resumo guardado aparece; desatualizado, oferece «Resumir de novo»', async () => {
    const tree = await mount(EMAIL_CTX({ summaries: { '2026-10-28': { text: 'Resumo antigo.', stale: true } } }));
    const day = textOf(section(tree, '28-10-2026'));
    assert.match(day, /Resumo antigo\./);
    assert.match(day, /há emails novos desde este resumo/);
    assert.equal(button(tree, 'Resumir de novo').length, 1);
});

test('com a IA desligada, o resumo guardado continua visível mas sem botão', async () => {
    const tree = await mount(EMAIL_CTX({ ai_enabled: false, summaries: { '2026-10-28': { text: 'Resumo antigo.', stale: true } } }));
    assert.match(textOf(section(tree, '28-10-2026')), /Resumo antigo\./);
    assert.equal(button(tree, 'Resumir de novo').length, 0);
    assert.equal(button(tree, 'Resumir os emails deste dia').length, 0);
});

test('sem contexto de email (cargo sem acesso ao email do processo) não há resumo', async () => {
    const tree = await mount(null);
    assert.ok(section(tree, '28-10-2026'), 'âncora: o dia está desenhado');
    assert.doesNotMatch(textOf(tree), /Resumir os emails deste dia|Resumo do dia da MIDA/);
});
