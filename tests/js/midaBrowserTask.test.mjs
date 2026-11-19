// LF-1676 fase 1 — o ciclo de passos do widget com a extensão da Mida.
// Run: `node --test tests/js/midaBrowserTask.test.mjs`.
import { test } from 'node:test';
import assert from 'node:assert';
import { runBrowserTask, observationFrom, browserTaskSummary, plainPageText } from '../../resources/js/Components/Mida/browserTask.js';

const action = { kind: 'browser_task', run_id: 'a'.repeat(32), start_url: 'https://online.realvidaseguros.pt/AreaReservada/', hosts: ['online.realvidaseguros.pt'], allow_postback: true };
const snap = (n = 1) => ({ ok: true, result: { url: 'https://online.realvidaseguros.pt/x.aspx', title: 't', text: 'texto', links: [{ n, text: 'Apólice', href: null, kind: 'postback' }] } });

function fakes(serverActions, extension = {}) {
    const sent = [];
    const posted = [];
    const send = async (type, payload) => {
        sent.push({ type, payload });
        if (extension[type]) return extension[type](payload);
        return type === 'hello' ? { ok: true, result: { version: '0.1.0' } } : snap();
    };
    const post = async (runId, path, body) => {
        posted.push({ runId, path, body });
        return { action: path === 'stop' ? { type: 'stop', message: 'Parou.' } : serverActions.shift() };
    };
    return { sent, posted, send, post };
}

test('no extension: the run does not start and says how to install it', async () => {
    const f = fakes([], { hello: () => ({ ok: false, error: 'extension_missing' }) });
    const final = await runBrowserTask(action, { post: f.post, send: f.send });
    assert.strictEqual(final.type, 'stop');
    assert.match(final.message, /extensão/);
    assert.deepStrictEqual(f.posted, []);
});

test('start → click → fetch → done, each step relayed to the server and the extension', async () => {
    const f = fakes([
        { type: 'click', n: 1, label: 'Apólice', allow_postback: true, hosts: action.hosts },
        { type: 'fetch', n: 2, label: 'CP', allow_postback: true, hosts: action.hosts },
        { type: 'done', message: 'Feito.', documents: [{ name: 'CP.pdf', size: 1 }], policy_number: '07/1' },
    ], { fetch: () => ({ ok: true, result: { download: { filename: 'CP.pdf', size: 1, state: 'complete', path: '/home/x/CP.pdf' }, snapshot: snap().result } }) });
    const final = await runBrowserTask(action, { post: f.post, send: f.send });

    assert.strictEqual(final.type, 'done');
    assert.deepStrictEqual(f.sent.map((s) => s.type), ['hello', 'start', 'click', 'fetch', 'stop']);
    assert.deepStrictEqual(f.sent[1].payload, { url: action.start_url, hosts: action.hosts, allowPostback: true, web: false });
    assert.deepStrictEqual(f.sent[2].payload, { n: 1, allowPostback: true, hosts: action.hosts, web: false });
    // The server gets the file NAME, size and state only: never bytes nor a path.
    const third = f.posted[2].body.observation;
    assert.deepStrictEqual(third.download, { filename: 'CP.pdf', size: 1, state: 'complete' });
    assert.ok(!JSON.stringify(f.posted).includes('/home/x'));
});

test('an extension error goes to the server as an error, not as a page', () => {
    assert.deepStrictEqual(observationFrom({ ok: false, error: 'stopped_by_user' }), { error: 'stopped_by_user' });
});

test('«Parar» discards a click returned by a pending step', async () => {
    let stop = false;
    const f = fakes([{ type: 'click', n: 1, hosts: action.hosts }]);
    const final = await runBrowserTask(action, {
        post: async (runId, path, body) => {
            if (path === 'step') stop = true;
            return f.post(runId, path, body);
        },
        send: f.send,
        stopped: () => stop,
    });
    assert.strictEqual(final.type, 'stop');
    assert.deepStrictEqual(f.sent.map((command) => command.type), ['hello', 'start', 'stop']);
    assert.deepStrictEqual(f.posted.map((request) => request.path), ['step', 'stop']);
});

test('the summary lists the downloaded files', () => {
    const text = browserTaskSummary({ message: 'Feito.', documents: [{ name: 'CP.pdf' }, { name: 'Recibo.pdf' }], policy_number: '07/1' });
    assert.match(text, /computador/);
    assert.match(text, /- CP\.pdf/);
    assert.match(text, /- Recibo\.pdf/);
});

test('site runs: the summary lists each file with its link text and source URL', () => {
    const src = 'https://www.realvidaseguros.pt/documentos/0a1b.pdf';
    const text = browserTaskSummary({ message: 'Feito.', documents: [{ name: '0a1b.pdf', size: 9, source: src, label: 'Download Brochura' }], policy_number: null });
    assert.match(text, /computador/);
    assert.ok(text.includes(`- Download Brochura: 0a1b.pdf (origem: ${src})`), text);
    assert.ok(!text.includes('apólice'));
});

test('site runs: the start goes to the approved site with postbacks off', async () => {
    const site = { kind: 'browser_task', label: 'o site www.realvidaseguros.pt', run_id: 'b'.repeat(32), start_url: 'https://www.realvidaseguros.pt/', hosts: ['www.realvidaseguros.pt'], allow_postback: false };
    const f = fakes([{ type: 'done', message: 'Feito.' }]);
    const statuses = [];
    await runBrowserTask(site, { post: f.post, send: f.send, onStatus: (t) => statuses.push(t) });
    assert.deepStrictEqual(f.sent[1].payload, { url: site.start_url, hosts: site.hosts, allowPostback: false, web: false });
    assert.strictEqual(statuses[0], 'A abrir o site www.realvidaseguros.pt…');
});

test('#1034 review: page text in the summary cannot form a markdown link or HTML', () => {
    const text = browserTaskSummary({ message: 'Feito.', documents: [{ name: '[x](https://phish.example)<img src=x>.pdf', label: '[Atualize os dados](https://phish.example)', source: 'https://www.realvidaseguros.pt/documentos/a.pdf' }] });
    assert.ok(!text.includes(']('), text);
    assert.ok(!text.includes('<'), text);
    assert.match(text, /Atualize os dados/);
    assert.strictEqual(plainPageText('`a` [b] <c>'), 'a b c');
});

test('LF-100716: a whole-web run asks the extension for the web; each step relays the server\'s web flag', async () => {
    const web = { kind: 'browser_task', label: 'o site dre.pt', run_id: 'c'.repeat(32), start_url: 'https://dre.pt/', hosts: ['www.realvidaseguros.pt'], allow_postback: false, web: true };
    const f = fakes([
        { type: 'click', n: 1, label: 'Lei', allow_postback: false, hosts: web.hosts, web: true },
        { type: 'click', n: 2, label: 'Outra', allow_postback: false, hosts: web.hosts, web: false },
        { type: 'done', message: 'Feito.' },
    ]);
    await runBrowserTask(web, { post: f.post, send: f.send, confirmOpen: async () => true });
    assert.deepStrictEqual(f.sent[1].payload, { url: web.start_url, hosts: web.hosts, allowPostback: false, web: true, allow: [] });
    assert.strictEqual(f.sent[2].payload.web, true);
    assert.strictEqual(f.sent[3].payload.web, false);
    // 'true' (string) is not true.
    const f2 = fakes([{ type: 'done', message: 'x' }]);
    await runBrowserTask({ ...web, web: 'true' }, { post: f2.post, send: f2.send, confirmOpen: async () => true });
    assert.strictEqual(f2.sent[1].payload.web, false);
});

test('LF-100716 (TOConline): the server\'s explicit allow list goes to the extension on whole-web commands only', async () => {
    const web = { kind: 'browser_task', label: 'o site app.toconline.pt', run_id: 'e'.repeat(32), start_url: 'https://app.toconline.pt/', hosts: [], allow_postback: false, web: true, allow: ['app.toconline.pt', 7] };
    const f = fakes([
        { type: 'click', n: 1, label: 'Faturas', allow_postback: false, hosts: [], web: true, allow: ['app.toconline.pt'] },
        { type: 'fetch', n: 2, label: 'PDF', allow_postback: false, hosts: [], web: true, allow: ['app.toconline.pt'] },
        { type: 'click', n: 3, label: 'Lista', allow_postback: false, hosts: ['www.realvidaseguros.pt'], web: false, allow: ['app.toconline.pt'] },
        { type: 'done', message: 'Feito.' },
    ]);
    await runBrowserTask(web, { post: f.post, send: f.send, confirmOpen: async () => true });
    assert.deepStrictEqual(f.sent[1].payload.allow, ['app.toconline.pt'], 'só strings');
    assert.deepStrictEqual(f.sent[2].payload.allow, ['app.toconline.pt']);
    assert.deepStrictEqual(f.sent[3].payload.allow, ['app.toconline.pt']);
    assert.ok(!('allow' in f.sent[4].payload), 'um passo de lista não leva allow');
});

test('LF-100716: the observation says whether the extension ran on the whole web (only a strict true counts)', () => {
    assert.strictEqual(observationFrom({ ok: true, result: { url: 'https://dre.pt/', links: [], web: true } }).web, true);
    assert.strictEqual(observationFrom({ ok: true, result: { url: 'https://dre.pt/', links: [], web: 'true' } }).web, false);
    assert.strictEqual(observationFrom({ ok: true, result: { url: 'https://dre.pt/', links: [] } }).web, false);
    assert.strictEqual(observationFrom({ ok: true, result: { download: { filename: 'a.pdf', size: 1, state: 'complete' }, snapshot: { url: 'https://dre.pt/', links: [], web: true } } }).web, true);
});

// ------------------------------------------------- LF-100716 (t44 MED-2): click to open

const webAction = { kind: 'browser_task', label: 'o site exemplo.pt', run_id: 'd'.repeat(32), start_url: 'https://www.exemplo.pt/pesquisa?q=seguro%20vida', hosts: [], allow_postback: false, web: true };

test('LF-100716: a whole-web run opens nothing until the person clicks «Abrir»; the URL shown is the URL opened', async () => {
    const f = fakes([{ type: 'done', message: 'Feito.' }]);
    const shown = [];
    let sentBeforeClick = null;
    const final = await runBrowserTask(webAction, {
        post: f.post, send: f.send,
        confirmOpen: async (url) => { shown.push(url); sentBeforeClick = f.sent.length; return true; },
    });
    assert.strictEqual(final.type, 'done');
    assert.deepStrictEqual(shown, [webAction.start_url]);
    assert.strictEqual(sentBeforeClick, 0, 'nothing sent to the extension before the click');
    assert.strictEqual(f.sent.find((s) => s.type === 'start').payload.url, shown[0]);
});

test('LF-100716: «Cancelar» (or no answer) opens nothing and stops the run on the server', async () => {
    for (const confirmOpen of [async () => false, async () => 'true', undefined]) {
        const f = fakes([]);
        const final = await runBrowserTask(webAction, { post: f.post, send: f.send, ...(confirmOpen ? { confirmOpen } : {}) });
        assert.strictEqual(final.type, 'stop');
        assert.deepStrictEqual(f.sent, [], 'the extension is never asked');
        assert.deepStrictEqual(f.posted.map((p) => p.path), ['stop']);
    }
});

test('LF-100716: list runs never ask for the click (unchanged)', async () => {
    const f = fakes([{ type: 'done', message: 'Feito.' }]);
    let asked = false;
    await runBrowserTask(action, { post: f.post, send: f.send, confirmOpen: async () => { asked = true; return false; } });
    assert.strictEqual(asked, false);
    assert.strictEqual(f.sent[1].type, 'start');
});

test('LF-100716: the widget shows «A Mida quer abrir: <URL>» with «Abrir» and «Cancelar», as text', async () => {
    const fs = await import('node:fs');
    const c = fs.readFileSync(new URL('../../resources/js/Components/Mida/BrowserOpenConfirm.jsx', import.meta.url), 'utf8');
    assert.match(c, /A Mida quer abrir: <span[^>]*>\{url\}<\/span>/);
    assert.match(c, />Abrir<\/button>/);
    assert.match(c, />Cancelar<\/button>/);
    assert.ok(!/dangerouslySetInnerHTML|href=/.test(c));
    const w = fs.readFileSync(new URL('../../resources/js/Components/Mida/MidaWidget.jsx', import.meta.url), 'utf8');
    assert.match(w, /confirmOpen: \(url\) =>/);
    assert.strictEqual((w.match(/<BrowserOpenConfirm /g) || []).length, 2, 'both widget layouts');
});

// LF-100715 — escrever num campo, percorrer a página, voltar atrás.
test('LF-100715: type, scroll and back go to the extension with the step\'s rules; never a submit flag', async () => {
    const site = { ...action, allow_postback: false, hosts: ['www.fidelidade.pt'] };
    const f = fakes([
        { type: 'type', f: 2, text: 'Real Habitação', label: 'Pesquisar', hosts: site.hosts, web: false },
        { type: 'scroll', direction: 'down', hosts: site.hosts, web: false },
        { type: 'back', hosts: site.hosts, web: false },
        { type: 'done', message: 'Feito.' },
    ]);
    const statuses = [];
    await runBrowserTask(site, { post: f.post, send: f.send, onStatus: (t) => statuses.push(t) });
    assert.deepStrictEqual(f.sent.map((s) => s.type), ['hello', 'start', 'type', 'scroll', 'back', 'stop']);
    assert.deepStrictEqual(f.sent[2].payload, { f: 2, text: 'Real Habitação', hosts: site.hosts, web: false });
    assert.deepStrictEqual(f.sent[3].payload, { direction: 'down', hosts: site.hosts, web: false });
    assert.deepStrictEqual(f.sent[4].payload, { hosts: site.hosts, web: false });
    assert.ok(statuses.includes('A escrever em «Pesquisar»…'));
});

test('LF-100715: the observation carries the fields (label and kind only) and the login flag', () => {
    const obs = observationFrom({ ok: true, result: { url: 'https://x.pt/', links: [], login: true,
        fields: [{ f: 1, label: 'Pesquisar', type: 'search', value: 'nunca' }] } });
    assert.deepStrictEqual(obs.fields, [{ f: 1, label: 'Pesquisar', type: 'search' }]);
    assert.strictEqual(obs.login, true);
    assert.ok(!JSON.stringify(obs).includes('nunca'), 'a value the extension might send is dropped');
    assert.strictEqual(observationFrom({ ok: true, result: { url: 'https://x.pt/', links: [], login: 'true' } }).login, false);
});
