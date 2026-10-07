// LF-1469 (revisão B do #575) — a caixa «Comunicação do processo» a FUNCIONAR,
// não só desenhada: monta o ProcessTimeline inteiro num renderizador sem DOM
// (reactHarness), com o axios e o Modal trocados por duplos, e carrega nos
// botões como a gestora:
//   - «Enviar email» → o modal do email ao cliente abre, com o assunto padrão;
//   - o filtro «Emails» → o pedido seguinte à timeline leva as três fontes;
//   - «Responder» numa entrada de email ao cliente → o modal abre com «Re: assunto».
// Pôr qualquer destes handlers a não fazer nada (onEmail, onPick,
// onReplyClient) tem de pôr isto vermelho — o processTimelineComposer só
// prova que os botões existem.
//
//   node --test tests/js/processTimelineBehaviour.test.mjs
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
    async post(url, body) { t().calls.push({ url, body }); return { data: {} }; },
};`;
const INERTIA_STUB = `export const router = { post() {}, reload() {}, get() {}, visit() {} };
export const usePage = () => ({ props: { auth: { user: { id: 1 } } } });
export const Link = ({ children }) => children ?? null;`;

async function load() {
    const dir = realpathSync(bundleDir('tl-behaviour-'));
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

// O que o browser daria ao componente.
const memory = new Map();
globalThis.localStorage = { getItem: (k) => memory.get(k) ?? null, setItem: (k, v) => memory.set(k, String(v)), removeItem: (k) => memory.delete(k) };
globalThis.window = globalThis;
globalThis.location = { hash: '' };
globalThis.dispatchEvent = () => true;
globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
globalThis.route = (name) => `/__route__/${name}`;

const SUBJECT = 'Processo nº 7123 — Abertura de conta';
const ITEM = {
    key: 'client_email:12', id: 12, source: 'client_email', direction: 'out',
    at: '2026-10-07T09:30:00+01:00', at_formatted: '07-10-2026 09:30', day: '2026-10-07',
    author: { name: 'Ana Gestora', role: 'Equipa', kind: 'staff' }, title: SUBJECT,
    preview: 'Bom dia', body: 'Bom dia', recipients: ['Joana Martins'], attachments: [], status: null,
    channel: { kind: 'mailbox', label: 'Pela caixa de email de Ana Gestora' },
    meta: { subject: SUBJECT, links: [], attachments_count: 0, attachment_names: [], can_validate: false, can_reply: true },
};
const STATE = {
    refusal: null, subject_default: 'Processo nº 7123 — ', sender: null,
    mailbox: { address: 'ana.gestora@lfimovida.pt', name: 'Ana Gestora' },
    recipients: { holder1: { label: '1.º titular', name: 'Joana Martins', email: 'joana@cliente.test' }, holder2: null, consultant: null },
    can_attach_documents: false, documents: [], limits: {}, reply_days: 14, consultant_document_ids: [], can_validate: false, emails: [],
    // LF-1469 (ronda 4): os bancos do processo, para quem pode «enviar aos bancos».
    banks: [{ id: 7, bank_name: 'BPI', email: 'gestor@bpi.test', gestor_nome: 'Gestor BPI' }],
};
const SOURCES = ['note', 'whatsapp', 'email', 'client_email', 'client_reply', 'platform'];

globalThis.__tl = {
    calls: [],
    respond(url, params) {
        if (url.includes('client-email.state')) return STATE;
        const want = params.sources;
        return {
            items: !want || want.includes('client_email') ? [ITEM] : [],
            next_cursor: null,
            counts: Object.fromEntries(SOURCES.map((s) => [s, s === 'client_email' ? 1 : 0])),
            sources: SOURCES.map((key) => ({ key, label: key })),
            chips: [
                { key: 'note', label: 'Notas', sources: ['note'] },
                { key: 'whatsapp', label: 'WhatsApp', sources: ['whatsapp'] },
                { key: 'email', label: 'Emails', sources: ['email', 'client_email', 'client_reply'] },
                { key: 'platform', label: 'Automáticos', sources: ['platform'] },
            ],
            people: [], email: null, candidates: [], withdrawn: false,
        };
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
const button = (tree, label) => findAll(tree, (n) => n.type === 'button' && textOf(n) === label)[0] ?? null;
const dialog = (tree) => findAll(tree, (n) => n.type === 'dialog')[0] ?? null;
const subjectInput = (tree) => findAll(dialog(tree), (n) => n.type === 'input' && n.props.type === 'text')[0];
const flush = () => act(async () => { for (let i = 0; i < 5; i++) await new Promise((r) => setTimeout(r, 0)); });

async function mount() {
    memory.clear();
    globalThis.__tl.calls = [];
    const tree = render(React.createElement(ProcessTimeline, {
        proposalId: 7, userId: 1, canAddNote: true, canEmailClient: true,
        whatsappMeta: { reply_state: 'ok' }, renderNoteComposer: () => null,
    }));
    await flush();
    return tree;
}

test('«Enviar email» abre o modal do email ao cliente, com o assunto padrão', async () => {
    const tree = await mount();
    // Âncora: a caixa carregou o estado do compositor e o botão está lá; o modal não.
    assert.ok(globalThis.__tl.calls.some((c) => c.url.includes('client-email.state')));
    const send = button(tree, 'Enviar email');
    assert.ok(send, 'o botão «Enviar email»');
    assert.equal(dialog(tree), null, 'fechado antes do clique');

    await act(async () => { await send.props.onClick(); });
    await flush();

    const d = dialog(tree);
    assert.ok(d, 'o modal abriu');
    assert.match(textOf(d), /Enviar email ao cliente/);
    assert.match(textOf(d), /Sai pela tua caixa de email/);
    assert.equal(subjectInput(tree).props.value, 'Processo nº 7123 — ');
});

test('o filtro «Emails» pede à timeline as três fontes', async () => {
    const tree = await mount();
    const chip = findAll(tree, (n) => n.type === 'button' && n.props.role === 'tab' && /^Emails/.test(textOf(n)))[0];
    assert.ok(chip, 'o filtro «Emails»');
    assert.equal(chip.props['aria-selected'], false);
    globalThis.__tl.calls = [];

    await act(async () => { chip.props.onClick(); });
    await flush();

    const tl = globalThis.__tl.calls.filter((c) => c.url.includes('process.timeline'));
    assert.ok(tl.length > 0, 'pediu de novo a timeline');
    assert.deepEqual(tl[tl.length - 1].params.sources, ['email', 'client_email', 'client_reply']);
    const after = findAll(tree, (n) => n.type === 'button' && n.props.role === 'tab' && /^Emails/.test(textOf(n)))[0];
    assert.equal(after.props['aria-selected'], true);
});

test('«Responder» num email ao cliente abre o mesmo modal com «Re: assunto»', async () => {
    const tree = await mount();
    const entry = findAll(tree, (n) => n.type === 'li' && n.props.id === 'tl-client_email-12')[0];
    assert.ok(entry, 'a entrada do email ao cliente');
    const reply = findAll(entry, (n) => n.type === 'button' && textOf(n) === 'Responder')[0];
    assert.ok(reply, '«Responder» na entrada');

    await act(async () => { await reply.props.onClick(); });
    await flush();

    assert.ok(dialog(tree), 'o modal abriu');
    assert.equal(subjectInput(tree).props.value, `Re: ${SUBJECT}`);
});

test('o modal mostra os bancos do processo e envia ao banco escolhido (só banco, sem titulares)', async () => {
    const tree = await mount();
    await act(async () => { await button(tree, 'Enviar email').props.onClick(); });
    await flush();
    const d = dialog(tree);
    const group = findAll(d, (n) => n.props?.['data-testid'] === 'client-email-banks')[0];
    assert.ok(group, 'o grupo «Bancos do processo»');
    assert.match(textOf(group), /Bancos do processo/);
    assert.match(textOf(group), /BPI/);

    // Tira o 1.º titular (vem marcado), escolhe o BPI, escreve e envia.
    const boxes = () => findAll(dialog(tree), (n) => n.type === 'input' && n.props.type === 'checkbox');
    const holder = boxes().find((n) => n.props.checked && n.props.name !== 'bank');
    await act(async () => { holder.props.onChange({ target: { checked: false } }); });
    const bank = boxes().find((n) => n.props.name === 'bank' && String(n.props.value) === '7');
    assert.equal(bank.props.checked, false);
    await act(async () => { bank.props.onChange({ target: { checked: true } }); });
    const body = findAll(dialog(tree), (n) => n.type === 'textarea')[0];
    await act(async () => { body.props.onChange({ target: { value: 'Bom dia, segue a informação.' } }); });
    globalThis.__tl.calls = [];
    await act(async () => { await button(tree, 'Enviar').props.onClick(); });
    await flush();

    const post = globalThis.__tl.calls.find((c) => c.url.includes('client-email.send'));
    assert.ok(post, 'enviou');
    assert.deepEqual(post.body.getAll('banks[]'), ['7']);
    assert.deepEqual(post.body.getAll('to[]'), []);
});
