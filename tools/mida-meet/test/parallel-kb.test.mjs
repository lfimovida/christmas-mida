// LF-101021 (part of LF-101018, André via t34 16/11): the knowledge-base answer starts together with the
// platform request instead of after it fails, so the two waits no longer add up. The platform's handled
// reply still wins (the KB text is dropped, never spoken), and a «sim» follow-up never touches the KB.
import { test, after, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
const { config } = h.lib.config;

const meetings = [];
let n = 48000;
afterEach(() => { config.parallelKb = true; });
after(() => meetings.forEach((m) => m.close()));
function meeting(overrides = {}) {
    const uuid = h.uuidFor(++n);
    const deps = h.fakeDeps(overrides);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false }, deps);
    meetings.push(m);
    m.emit = () => {};
    return { m, deps };
}
function avatar(m) {
    const messages = [];
    const ws = { readyState: 1, send(raw) {
        const msg = JSON.parse(raw); messages.push(msg);
        if (msg.type === 'speak') queueMicrotask(() => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome: 'completed' }, ws));
    }, close() {} };
    m.addAvatar(ws);
    return { spoken: () => messages.filter((x) => x.type === 'speak').map((x) => x.text) };
}
const handled = (extra = {}) => ({ handled: true, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: null, ...extra });
const notHandled = () => ({ handled: false, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: 'no tool' });
const isKbAnswer = (msgs) => /dirigiu-se a si/.test(msgs.at(-1).content);
// Records when the KB answer's LLM call starts and ends; takes `ms`.
function timedChat(ms, { fail = false } = {}) {
    const base = h.fakeChat();
    const log = [];
    const fn = async (msgs, o) => {
        if (!isKbAnswer(msgs)) return base(msgs, o);
        log.push(['kb-start', Date.now()]);
        await h.sleep(ms);
        log.push(['kb-end', Date.now()]);
        if (fail) throw new Error('Azure chat 500');
        return base(msgs, o);
    };
    fn.calls = base.calls; fn.log = log;
    return fn;
}
function platform(ms, ...answers) {
    const calls = [];
    const fn = async (meta, req) => {
        calls.push({ ...req, at: Date.now() });
        await h.sleep(ms);
        const next = answers.shift();
        if (next instanceof Error) throw next;
        return next ?? handled({ reply: 'Ok.' });
    };
    fn.calls = calls;
    return fn;
}
const live = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl').map((l) => l.text);

test('platform does not handle it: the KB answer was already running, so the waits overlap instead of adding up', async () => {
    const chat = timedChat(300);
    const ask = platform(300, notHandled());
    const { m } = meeting({ chat, askPlatformAssistant: ask });
    const av = avatar(m);
    const t0 = Date.now();
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    const took = Date.now() - t0;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    const kbStart = chat.log.find((x) => x[0] === 'kb-start')[1];
    assert.ok(kbStart - ask.calls[0].at < 100, `KB started with the platform request (${kbStart - ask.calls[0].at} ms apart)`);
    assert.ok(took < 550, `overlapped: ${took} ms (one after the other would be ≥ 600 ms)`);
    const t = h.lib.store.readJsonl(m.sid, 'decisions.jsonl').find((d) => d.kind === 'timing' && d.stage === 'answer_text');
    assert.equal(t.parallel, true);
});

test('platform handles it: only the platform reply is spoken; the KB text is dropped', async () => {
    const chat = timedChat(100);
    const ask = platform(300, handled({ reply: 'Criei a lead.' }));
    const { m } = meeting({ chat, askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    await h.sleep(150);
    assert.deepEqual(av.spoken(), ['Criei a lead.'], 'never two answers');
    assert.ok(!live(m).some((t) => /^Resposta:/.test(t)), 'the KB text is not in the minutes');
});

test('a «sim» follow-up never starts a KB answer', async () => {
    const chat = timedChat(50);
    const ask = platform(50,
        handled({ reply: 'Confirma: Criar lead?', awaitingConfirmation: true, expiresAt: new Date(Date.now() + 120000).toISOString() }),
        handled({ reply: 'Feito.', executed: ['M-1'] }));
    const { m } = meeting({ chat, askPlatformAssistant: ask });
    avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    const before = chat.log.filter((x) => x[0] === 'kb-start').length;
    await m.handleUtterance('Ana', 'Sim.');
    await m.chain;
    assert.equal(ask.calls.at(-1).followUp, true);
    assert.equal(chat.log.filter((x) => x[0] === 'kb-start').length, before, 'no KB call for the confirmation');
});

test('platform unavailable: the KB answer is spoken', async () => {
    const chat = timedChat(50);
    const ask = platform(50, new Error('timeout'));
    const { m } = meeting({ chat, askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
});

test('the KB answer fails while the platform handles it: no unhandled rejection, the platform reply is spoken', async () => {
    const unhandled = [];
    const onU = (e) => unhandled.push(e);
    process.on('unhandledRejection', onU);
    try {
        const chat = timedChat(20, { fail: true });
        const ask = platform(200, handled({ reply: 'Criei a lead.' }));
        const { m } = meeting({ chat, askPlatformAssistant: ask });
        const av = avatar(m);
        await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
        await m.chain;
        await h.sleep(50);
        assert.deepEqual(av.spoken(), ['Criei a lead.']);
        assert.equal(unhandled.length, 0);
    } finally { process.off('unhandledRejection', onU); }
});

test('MIDA_MEET_PARALLEL_KB=0: the old order (KB only after the platform answers)', async () => {
    config.parallelKb = false;
    const chat = timedChat(100);
    const ask = platform(200, notHandled());
    const { m } = meeting({ chat, askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    const kbStart = chat.log.find((x) => x[0] === 'kb-start')[1];
    assert.ok(kbStart - ask.calls[0].at >= 190, 'KB started after the platform');
});

test('the platform answers while the KB search is still running: the KB LLM call is skipped (no cost for nothing)', async () => {
    const chat = timedChat(50);
    const searchKb = async () => { await h.sleep(300); return [{ src: 'seguro-saude.md', h: 'Coberturas', c: 'O seguro cobre consultas.' }]; };
    const ask = platform(50, handled({ reply: 'Criei a lead.' }));
    const { m } = meeting({ chat, searchKb, askPlatformAssistant: ask });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    await h.sleep(400); // the search finishes after the platform reply
    assert.deepEqual(av.spoken(), ['Criei a lead.']);
    assert.equal(chat.log.filter((x) => x[0] === 'kb-start').length, 0, 'no KB LLM call after the platform answered');
});
