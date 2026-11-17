// LF-1661 fatia B — a interface dos ficheiros no chat da Mida.
//
// O que protege: com a flag desligada não aparece nada (nem clipe, nem
// câmara, nem ficheiros); as verificações no browser são as do servidor (5 por
// mensagem, PDF/JPG/PNG, 15 MB) e recusam SEM pedido; cada ficheiro passa por
// a carregar → pronto/erro, com a mensagem do servidor tal e qual (422/429);
// a mensagem leva os `attachment_ids` dos prontos; o seletor do CC pesquisa,
// chama o /titular e mostra a recusa do servidor palavra por palavra.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import React from 'react';
import { loadModule } from './renderPage.mjs';
import { render, act } from './reactHarness.mjs';
import { precheck, formatSize, REFUSED_COUNT, REFUSED_SIZE, REFUSED_TYPE, ACCEPT } from '../../resources/js/Components/Mida/attachments/limits.js';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const mod = await loadModule('Components/Mida/attachments/MidaAttachments.jsx');
const { default: Picker, CC_QUESTION } = await loadModule('Components/Mida/attachments/MidaCitizenCardPicker.jsx');
const { useMidaAttachments, attachmentsRefused, MidaAttachButtons, MidaPendingAttachments, MidaMessageAttachments } = mod;

globalThis.document ??= { querySelector: () => null };
const calls = [];
let reply = () => Promise.resolve({ data: {} });
globalThis.window = {
    axios: {
        post: (...args) => { calls.push(['post', ...args]); return reply('post', ...args); },
        get: (...args) => { calls.push(['get', ...args]); return reply('get', ...args); },
    },
};

const all = (node, pred) => (node.children ?? []).flatMap((child) => [...(pred(child) ? [child] : []), ...all(child, pred)]);
const text = (node) => (node.text ?? '') + (node.children ?? []).map(text).join('');
const file = (name, size, type) => ({ name, size, type });
const MB = 1024 * 1024;
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function mountHook(props) {
    let hook;
    function Runner(p) {
        hook = useMidaAttachments(p);
        return React.createElement('div', null,
            React.createElement(MidaAttachButtons, { attachments: hook }),
            React.createElement(MidaPendingAttachments, { attachments: hook }));
    }
    const tree = render(React.createElement(Runner, props));
    return { tree, get: () => hook };
}

test('precheck mirrors the server limits with its pt-PT sentences', () => {
    assert.equal(precheck([file('a.pdf', 1000, 'application/pdf')]), null);
    assert.equal(precheck([file('a.jpg', 1000, 'image/jpeg'), file('b.png', 1000, 'image/png')], 3), null);
    assert.equal(precheck([file('a.JPEG', 1000, '')]), null, 'sem tipo, vale a extensão');
    assert.equal(precheck([file('a.pdf', 1000, 'application/pdf')], 5), REFUSED_COUNT);
    assert.equal(precheck(Array.from({ length: 6 }, (_, i) => file(`${i}.pdf`, 10, 'application/pdf'))), REFUSED_COUNT);
    assert.equal(precheck([file('a.heic', 1000, 'image/heic')]), REFUSED_TYPE, 'o servidor não aceita HEIC');
    assert.equal(precheck([file('a.svg', 1000, 'image/svg+xml')]), REFUSED_TYPE);
    assert.equal(precheck([file('a.docx', 1000, '')]), REFUSED_TYPE);
    assert.equal(precheck([file('a.pdf', 15 * MB + 1, 'application/pdf')]), REFUSED_SIZE);
    assert.equal(precheck([file('a.pdf', 15 * MB, 'application/pdf')]), null);
    assert.equal(precheck([file('a.pdf', 0, 'application/pdf')]), REFUSED_SIZE);
    assert.equal(REFUSED_COUNT, 'Pode enviar até 5 ficheiros de cada vez.');
    assert.equal(ACCEPT.includes('heic'), false);
    assert.equal(formatSize(2.4 * MB), '2,4 MB');
    assert.equal(formatSize(820 * 1024), '820 KB');
});

test('flag off: no clip, no camera, no chips, and files are ignored', async () => {
    calls.length = 0;
    const h = mountHook({ enabled: false, conversationId: 1, ensureConversation: async () => 1 });
    assert.equal(all(h.tree, (n) => n.type === 'button' || n.type === 'input').length, 0);
    await act(async () => { await h.get().addFiles([file('a.pdf', 10, 'application/pdf')]); });
    assert.equal(h.get().items.length, 0);
    assert.equal(calls.length, 0);
    h.tree.unmount();
});

test('flag on: the clip accepts exactly what the server accepts; no camera without a touch screen', () => {
    const h = mountHook({ enabled: true, conversationId: 1, ensureConversation: async () => 1 });
    const inputs = all(h.tree, (n) => n.type === 'input');
    assert.equal(inputs.length, 1);
    assert.equal(inputs[0].props.accept, ACCEPT);
    assert.equal(all(h.tree, (n) => n.type === 'button' && n.props['aria-label']?.startsWith('Anexar')).length, 1);
    h.tree.unmount();
});

test('on a phone the camera input asks for the rear camera', () => {
    window.matchMedia = (q) => ({ matches: q === '(pointer: coarse)', addEventListener() {}, removeEventListener() {} });
    try {
        const h = mountHook({ enabled: true, conversationId: 1, ensureConversation: async () => 1 });
        const camera = all(h.tree, (n) => n.type === 'input' && n.props.capture);
        assert.equal(camera.length, 1);
        assert.equal(camera[0].props.capture, 'environment');
        assert.equal(camera[0].props.accept, 'image/*');
        h.tree.unmount();
    } finally {
        delete window.matchMedia;
    }
});

test('a pre-check refusal shows the sentence and sends nothing', async () => {
    calls.length = 0;
    const h = mountHook({ enabled: true, conversationId: 1, ensureConversation: async () => 1 });
    await act(async () => { await h.get().addFiles([file('grande.pdf', 16 * MB, 'application/pdf')]); });
    assert.equal(h.get().notice, REFUSED_SIZE);
    assert.equal(calls.length, 0);
    assert.match(text(h.tree), /Cada ficheiro pode ter até 15 MB\./);
    h.tree.unmount();
});

test('chips go uploading → ready, the upload creates the conversation first, and take() gives the ids to send', async () => {
    calls.length = 0;
    let finish;
    reply = () => new Promise((resolve) => { finish = resolve; });
    let created = 0;
    const h = mountHook({ enabled: true, conversationId: null, ensureConversation: async () => { created += 1; return 42; } });
    let pending;
    await act(async () => { pending = h.get().addFiles([file('recibo.pdf', 2048, 'application/pdf'), file('foto.jpg', 4096, 'image/jpeg')]); await sleep(0); });
    assert.equal(created, 1, 'sem conversa, o primeiro ficheiro cria-a');
    assert.deepEqual(h.get().items.map((i) => i.status), ['uploading', 'uploading']);
    assert.equal(h.get().busy, true);
    assert.match(text(h.tree), /A carregar…/);
    const [, url, form] = calls[0];
    assert.equal(url, '/web-api/mida/conversations/42/attachments');
    assert.equal(form.getAll('files[]').length, 2);

    await act(async () => {
        finish({ data: { attachments: [
            { id: 7, name: 'recibo.pdf', mime: 'application/pdf', size: 2048, cc_suspected: false, cc_locked: false },
            { id: 8, name: 'foto.jpg', mime: 'image/jpeg', size: 4096, cc_suspected: false, cc_locked: false },
        ] } });
        await pending;
    });
    assert.deepEqual(h.get().items.map((i) => [i.status, i.id]), [['ready', 7], ['ready', 8]]);
    assert.equal(h.get().busy, false);

    let taken;
    act(() => { taken = h.get().take(); });
    assert.deepEqual(taken.map((a) => a.id), [7, 8]);
    assert.equal(h.get().items.length, 0);
    h.tree.unmount();
});

test('server refusals are shown verbatim on the chip: per-file 422 and the daily 429', async () => {
    const h = mountHook({ enabled: true, conversationId: 3, ensureConversation: async () => 3 });
    reply = () => Promise.reject({ response: { status: 422, data: { message: 'Não consegui abrir esta imagem.', errors: { 'files.1': ['Não consegui abrir esta imagem.'] } } } });
    await act(async () => { await h.get().addFiles([file('a.pdf', 10, 'application/pdf'), file('b.png', 10, 'image/png')]); });
    assert.deepEqual(h.get().items.map((i) => [i.status, i.error]), [['error', 'Não consegui abrir esta imagem.'], ['error', 'Não consegui abrir esta imagem.']]);
    assert.match(text(h.tree), /Não consegui abrir esta imagem\./);

    const daily = 'Atingiu o limite diário de ficheiros enviados à Mida. Volte a tentar amanhã.';
    reply = () => Promise.reject({ response: { status: 429, data: { message: daily, limit_reached: true } } });
    act(() => { h.get().items.forEach((i) => h.get().remove(i.key)); });
    await act(async () => { await h.get().addFiles([file('c.pdf', 10, 'application/pdf')]); });
    assert.equal(h.get().items[0].status, 'error');
    assert.equal(h.get().items[0].error, daily);
    let taken;
    act(() => { taken = h.get().take(); });
    assert.equal(taken.length, 0, 'um ficheiro com erro nunca vai na mensagem');

    // Remover tira o chip.
    const remove = all(h.tree, (n) => n.type === 'button' && n.props['aria-label'] === 'Remover c.pdf')[0];
    act(() => remove.props.onClick());
    assert.equal(h.get().items.length, 0);
    h.tree.unmount();
});

test('phone fixes (UI review #1049): the remove ✕ is a 44 px target and the placeholder is short on a phone', () => {
    const h = mountHook({ enabled: true, conversationId: 3, ensureConversation: async () => 3 });
    reply = () => new Promise(() => {});
    act(() => { h.get().addFiles([file('a.pdf', 10, 'application/pdf')]); });
    const remove = all(h.tree, (n) => n.type === 'button' && n.props['aria-label'] === 'Remover a.pdf')[0];
    assert.ok(remove, 'o chip tem o botão Remover');
    const classes = remove.props.className.split(/\s+/);
    assert.ok(classes.includes('h-11') && classes.includes('w-11'), `44×44 px: ${remove.props.className}`);
    // lf-uiux LOW 1: 44 − 2×14 = 16 px na linha (text-xs), o chip não cresce.
    assert.ok(classes.includes('-my-3.5'), `sem crescer o chip: ${remove.props.className}`);
    h.tree.unmount();

    const widget = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
    // `compact` é o mesmo (max-width: 639px) que já encolhe o painel no telemóvel.
    assert.match(widget, /placeholder=\{compact \? "Mensagem…" : "Escreva a sua mensagem…"\}/);
});

test('the widget sends the ready ids as attachment_ids, and only with the flag on', () => {
    const widget = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
    const mount = readFileSync(join(root, 'resources/js/Components/Mida/MidaMount.jsx'), 'utf8');
    assert.match(widget, /useMidaAttachments\(\{ enabled: enabled && chatUploads, conversationId, ensureConversation \}\)/);
    assert.match(widget, /const sentFiles = attachments\.take\(\);\s*if \(sentFiles\.length\) client\.attachment_ids = sentFiles\.map\(\(a\) => a\.id\);/);
    // `client` vai nos dois caminhos (stream e o normal).
    assert.match(widget, /body: JSON\.stringify\(\{ message: text, \.\.\.client \}\)/);
    assert.match(widget, /\{ message: text, \.\.\.client \}/);
    assert.match(widget, /chatUploads = false/);
    assert.match(mount, /useLivePageFlag\("midaChatUploads"\)/);
    assert.match(mount, /chatUploads=\{chatUploads\}/);
});

test('sent attachments are download links to the owner-only route', () => {
    const tree = render(React.createElement(MidaMessageAttachments, { items: [{ id: 9, name: 'recibo.pdf', mime: 'application/pdf', size: 2048 }] }));
    const link = all(tree, (n) => n.type === 'a')[0];
    assert.equal(link.props.href, '/web-api/mida/attachments/9/ficheiro');
    assert.equal(link.props.target, '_blank');
    tree.unmount();
});

test('the CC picker searches, calls /titular and shows the server refusal word for word', async () => {
    calls.length = 0;
    const refusal = 'Este titular ainda não assinou o consentimento RGPD: a leitura automática do CC só fica disponível depois da assinatura.';
    reply = (_method, url) => (url.endsWith('/titulares')
        ? Promise.resolve({ data: { results: [{ proposal_id: 11, process_number: 'LFS.11.001', account_holder_id: 22, name: 'Titular Sintético', first_holder: true }] } })
        : Promise.reject({ response: { status: 409, data: { message: refusal, read: false } } }));
    const unlocked = [];
    const tree = render(React.createElement(Picker, { attachment: { id: 5 }, onUnlocked: (a) => unlocked.push(a) }));
    assert.match(text(tree), new RegExp(CC_QUESTION.replace(/[.?]/g, '\\$&')));
    assert.equal(CC_QUESTION, 'Parece um Cartão de Cidadão. A que processo e titular pertence?');

    const input = all(tree, (n) => n.type === 'input')[0];
    act(() => input.props.onChange({ target: { value: 'Titular' } }));
    await act(async () => { await sleep(350); });
    // POST com o nome no corpo: nunca no URL (logs de acesso, breadcrumbs do GlitchTip).
    assert.deepEqual(calls[0], ['post', '/web-api/mida/attachments/5/titulares', { q: 'Titular' }]);

    const choice = all(tree, (n) => n.type === 'button' && n.props['data-mida-cc-choice'] === '11-22')[0];
    assert.ok(choice, 'o resultado aparece como escolha');
    assert.match(text(choice), /LFS\.11\.001.*Titular Sintético.*1\.º titular/);
    await act(async () => { await choice.props.onClick(); });
    assert.deepEqual(calls[1], ['post', '/web-api/mida/attachments/5/titular', { proposal_id: 11, account_holder_id: 22 }]);
    const message = all(tree, (n) => n.props?.['data-mida-cc-message'])[0];
    assert.equal(text(message), refusal);
    assert.equal(unlocked.length, 0);

    // Com o consentimento assinado: read:true e o chip volta a ser um ficheiro normal.
    reply = () => Promise.resolve({ data: { read: true, attachment: { id: 5, cc_suspected: true, cc_locked: false } } });
    await act(async () => { await choice.props.onClick(); });
    assert.deepEqual(unlocked, [{ id: 5, cc_suspected: true, cc_locked: false }]);
    tree.unmount();
});

test('a locked CC chip offers the picker; once linked it does not', async () => {
    const item = { key: 'k', id: 5, name: 'cc.jpg', mime: 'image/jpeg', size: 2048, status: 'ready', cc_suspected: true, cc_locked: true };
    const tree = render(React.createElement(MidaMessageAttachments, { items: [item] }));
    const toggle = all(tree, (n) => n.type === 'button' && /Cartão de Cidadão por ligar/.test(text(n)))[0];
    assert.ok(toggle);
    act(() => toggle.props.onClick());
    assert.equal(all(tree, (n) => n.props?.['data-mida-cc-picker'] === 5).length, 1);
    tree.unmount();

    const linked = render(React.createElement(MidaMessageAttachments, { items: [{ ...item, cc_locked: false }] }));
    assert.equal(all(linked, (n) => n.type === 'button' && /Cartão de Cidadão por ligar/.test(text(n))).length, 0);
    linked.unmount();
});

test('changing conversation (or person) drops the files waiting for the old one', async () => {
    let props = { enabled: true, conversationId: 1, ensureConversation: async () => 1 };
    let hook, bump;
    function Runner() {
        const [, setV] = React.useState(0);
        bump = () => setV((v) => v + 1);
        hook = useMidaAttachments(props);
        return null;
    }
    const tree = render(React.createElement(Runner));
    reply = () => Promise.resolve({ data: { attachments: [{ id: 70, name: 'a.pdf', mime: 'application/pdf', size: 10 }] } });
    await act(async () => { await hook.addFiles([file('a.pdf', 10, 'application/pdf')]); });
    assert.equal(hook.items.length, 1);
    props = { ...props, conversationId: 2 };
    act(() => bump());
    assert.equal(hook.items.length, 0);
    // E a pessoa seguinte (conversa a null) também não os herda.
    await act(async () => { await hook.addFiles([file('b.pdf', 10, 'application/pdf')]); });
    props = { ...props, conversationId: null };
    act(() => bump());
    assert.equal(hook.items.length, 0);
    tree.unmount();
});

test('an upload that finishes after a conversation switch is dropped', async () => {
    let props = { enabled: true, conversationId: 1, ensureConversation: async () => 1 };
    let hook, bump, finish;
    function Runner() {
        const [, setV] = React.useState(0);
        bump = () => setV((v) => v + 1);
        hook = useMidaAttachments(props);
        return null;
    }
    const tree = render(React.createElement(Runner));
    reply = () => new Promise((resolve) => { finish = resolve; });
    let pending;
    await act(async () => { pending = hook.addFiles([file('a.pdf', 10, 'application/pdf')]); await sleep(0); });
    assert.equal(hook.items.length, 1);
    props = { ...props, conversationId: 2 };
    act(() => bump());
    assert.equal(hook.items.length, 0);
    await act(async () => { finish({ data: { attachments: [{ id: 71, name: 'a.pdf', mime: 'application/pdf', size: 10 }] } }); await pending; });
    assert.equal(hook.items.length, 0, 'o ficheiro da conversa anterior não aparece na nova');
    let taken;
    act(() => { taken = hook.take(); });
    assert.equal(taken.length, 0);

    // O mesmo com uma falha a chegar depois da troca: nenhum chip de erro na conversa nova.
    await act(async () => { pending = hook.addFiles([file('b.pdf', 10, 'application/pdf')]); await sleep(0); });
    let fail;
    reply = () => new Promise((_r, reject) => { fail = reject; });
    await act(async () => { pending = hook.addFiles([file('c.pdf', 10, 'application/pdf')]); await sleep(0); });
    props = { ...props, conversationId: 3 };
    act(() => bump());
    await act(async () => { fail({ response: { status: 500, data: { message: 'x' } } }); await pending; });
    assert.equal(hook.items.length, 0);
    tree.unmount();
});

test('a refused message keeps its files unless the refusal is about the files', () => {
    const r = (status, data) => ({ response: { status, data } });
    assert.equal(attachmentsRefused(r(422, { message: 'Um dos ficheiros já não está disponível. Volte a anexá-lo.' })), true);
    assert.equal(attachmentsRefused(r(422, { message: 'O envio de ficheiros à Mida não está disponível.' })), true);
    assert.equal(attachmentsRefused(r(422, { message: 'x', errors: { 'attachment_ids.0': ['x'] } })), true);
    assert.equal(attachmentsRefused(r(422, { message: 'x', errors: { attachment_ids: ['x'] } })), true);
    // Outras recusas (texto longo de mais, página) devolvem os ficheiros à caixa.
    assert.equal(attachmentsRefused(r(422, { message: 'O campo message não pode ter mais de 4000 caracteres.', errors: { message: ['x'] } })), false);
    assert.equal(attachmentsRefused(r(429, { message: 'limite', limit_reached: true })), false);
    assert.equal(attachmentsRefused(r(503, {})), false);
    assert.equal(attachmentsRefused(new Error('rede')), false);
    const widget = readFileSync(join(root, 'resources/js/Components/Mida/MidaWidget.jsx'), 'utf8');
    assert.match(widget, /if \(!attachmentsRefused\(e\)\) attachments\.restore\(sentFiles\);/);
});

test('a switch while the conversation is being created sends nothing to the old one', async () => {
    let created;
    let props = { enabled: true, conversationId: 1, ensureConversation: () => new Promise((resolve) => { created = resolve; }) };
    let hook, bump;
    function Runner() {
        const [, setV] = React.useState(0);
        bump = () => setV((v) => v + 1);
        hook = useMidaAttachments(props);
        return null;
    }
    const tree = render(React.createElement(Runner));
    calls.length = 0;
    reply = () => Promise.resolve({ data: { attachments: [] } });
    let pending;
    await act(async () => { pending = hook.addFiles([file('a.pdf', 10, 'application/pdf')]); await sleep(0); });
    props = { ...props, conversationId: 2 };
    act(() => bump());
    await act(async () => { created(1); await pending; });
    assert.equal(calls.length, 0, 'nenhum upload para a conversa anterior');
    assert.equal(hook.items.length, 0);
    tree.unmount();
});
