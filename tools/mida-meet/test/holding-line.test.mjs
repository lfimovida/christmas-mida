// LF-101022 (part of LF-101018, André via t34 16/11): when the answer's text is not ready 2 s after the
// question, Mida says «Um momento…» once: audio synthesised once and reused, never in the chat, never over
// someone, not in the minutes, and the answer still comes right after it.
import { test, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
const { config } = h.lib.config;

const meetings = [];
let n = 47000;
const PHRASE = 'Um momento…';
beforeEach(() => { config.holding.afterMs = 120; config.holding.phrase = PHRASE; });
after(() => { config.holding.afterMs = 0; meetings.forEach((m) => m.close()); });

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
        if (msg.type === 'speak') setTimeout(() => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome: 'completed' }, ws), 30);
    }, close() {} };
    m.addAvatar(ws);
    return { spoken: () => messages.filter((x) => x.type === 'speak').map((x) => x.text) };
}
// The answer's LLM call takes `ms`; everything else is the harness fake.
const slowChat = (ms) => { const base = h.fakeChat(); const fn = async (msgs, o) => { if (/dirigiu-se a si/.test(msgs.at(-1).content)) await h.sleep(ms); return base(msgs, o); }; fn.calls = base.calls; return fn; };
const countingTts = () => { const calls = []; const fn = async (text) => { calls.push(text); return h.fakeTts(text); }; fn.calls = calls; return fn; };
const live = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl').map((l) => l.text);
const decisions = (m, kind) => h.lib.store.readJsonl(m.sid, 'decisions.jsonl').filter((d) => d.kind === kind);

test('answer slower than the threshold: «Um momento…» first, then the answer; not in the minutes nor in the speech timings', async () => {
    const { m } = meeting({ chat: slowChat(500) });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.deepEqual(av.spoken(), [PHRASE, 'Resposta: o que cobre o seguro de saúde?']);
    assert.ok(!live(m).includes(PHRASE), 'the filler is not in the live transcript / minutes');
    assert.ok(live(m).includes('Resposta: o que cobre o seguro de saúde?'));
    assert.equal(decisions(m, 'holding').length, 1);
    assert.equal(decisions(m, 'timing').filter((t) => t.stage === 'speech').length, 1, 'latency rows measure the answer only');
});

test('answer ready before the threshold: no «Um momento…»', async () => {
    const { m } = meeting();
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    await h.sleep(200);
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    assert.equal(decisions(m, 'holding').length, 0);
});

test('at most once per question, and the audio is synthesised once and reused (one TTS charge)', async () => {
    const tts = countingTts();
    const { m } = meeting({ chat: slowChat(450), tts });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, primeira pergunta?');
    await m.chain;
    await m.handleUtterance('Rui', 'Mida, segunda pergunta?');
    await m.chain;
    assert.deepEqual(av.spoken(), [PHRASE, 'Resposta: primeira pergunta?', PHRASE, 'Resposta: segunda pergunta?']);
    assert.equal(tts.calls.filter((t) => t === PHRASE).length, 1, 'synthesised once');
    // another meeting on the same worker reuses it too
    const second = meeting({ chat: slowChat(450), tts });
    avatar(second.m);
    await second.m.handleUtterance('Ana', 'Mida, terceira pergunta?');
    await second.m.chain;
    assert.equal(tts.calls.filter((t) => t === PHRASE).length, 1, 'still once across meetings');
});

test('no avatar page: the filler is never written to the meeting chat', async () => {
    const { m, deps } = meeting({ chat: slowChat(400) });
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.ok(!deps.recall.calls.chat.some((c) => JSON.stringify(c).includes(PHRASE)));
    assert.equal(decisions(m, 'holding').length, 0);
});

test('someone is speaking when the threshold passes: skipped, never said over them; the answer still comes', async () => {
    const { m } = meeting({ chat: slowChat(400) });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    m.onSpeechOn('p2', 'Rui');
    await h.sleep(250);
    m.onSpeechOff('p2', 'Rui');
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
});

test('MIDA_MEET_HOLDING_AFTER_MS=0 turns it off; the platform path gets it too', async () => {
    config.holding.afterMs = 0;
    const a = meeting({ chat: slowChat(400) });
    const avA = avatar(a.m);
    await a.m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await a.m.chain;
    assert.deepEqual(avA.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    config.holding.afterMs = 120;
    const ask = async () => { await h.sleep(400); return { handled: true, reply: 'Criei a lead.', links: [], awaitingConfirmation: false, expiresAt: null, executed: ['create_lead'], reason: null }; };
    const b = meeting({ askPlatformAssistant: ask });
    const avB = avatar(b.m);
    await b.m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await b.m.chain;
    assert.deepEqual(avB.spoken(), [PHRASE, 'Criei a lead.']);
});

// a1 LOW-1 (t3y): the five guards below had no test that fails without them.
const RUI = { id: 7, name: 'Rui' };
const ANSWER = 'Resposta: o que cobre o seguro de saúde?';
async function interrupt(m, player) {
    const before = player.stops().length;
    h.vad(m, RUI, true);
    await h.waitFor(() => player.stops().length > before, { what: 'filler stopped', timeout: 3000, every: 5 });
    h.vad(m, RUI, false);
}
async function withTurn(values, fn) {
    const saved = { ...config.turn };
    Object.assign(config.turn, values);
    try { return await fn(); } finally { Object.assign(config.turn, saved); }
}

test('a barge-in on the filler is not kept for «continua»: only an answer is resumed', () => withTurn({ bargeInMinSpeechMs: 40, pauseMs: 50 }, async () => {
    const { m } = meeting({ chat: slowChat(900) });
    const player = h.fakePlayer(m, { playMs: (k) => (k === 1 ? 1500 : 20) });
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await h.waitFor(() => player.spoken().length === 1, { what: 'filler playing' });
    await interrupt(m, player);
    assert.equal(m.interrupted, null, 'nothing to resume after a cut «Um momento…»');
    await m.chain;
    assert.deepEqual(player.spoken(), [PHRASE, ANSWER]);
}));

test('a filler cut by a barge-in after its first sentence is not written to the minutes', () => withTurn({ bargeInMinSpeechMs: 40, pauseMs: 50 }, async () => {
    config.holding.phrase = 'Um momento, por favor. Estou a confirmar essa informação.';
    const { m } = meeting({ chat: slowChat(1200) });
    const player = h.fakePlayer(m, { playMs: (k) => (k === 2 ? 1500 : 20) });
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await h.waitFor(() => player.spoken().length === 2, { what: 'second filler sentence playing' });
    await interrupt(m, player);
    await m.chain;
    assert.deepEqual(player.spoken(), ['Um momento, por favor.', 'Estou a confirmar essa informação.', ANSWER]);
    assert.deepEqual(live(m).filter((t) => /momento|confirmar/.test(t)), [], 'no filler line in the live transcript / minutes');
}));

test('a filler cut by a TTS failure after its first sentence is not written to the minutes', async () => {
    config.holding.phrase = 'Um momento, por favor. Estou a confirmar essa informação.';
    const tts = async (text) => { if (text === 'Estou a confirmar essa informação.') throw new Error('TTS error'); return h.fakeTts(text); };
    const { m } = meeting({ chat: slowChat(500), tts });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.deepEqual(av.spoken(), ['Um momento, por favor.', ANSWER]);
    assert.deepEqual(live(m).filter((t) => /momento|confirmar/.test(t)), [], 'no filler line in the live transcript / minutes');
});

test('the answer becomes ready while the filler is being synthesised: the filler is dropped, never sent', async () => {
    const tts = async (text) => { if (text === PHRASE) await h.sleep(400); return h.fakeTts(text); };
    const { m } = meeting({ chat: slowChat(200), tts });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    await h.sleep(500); // the filler's audio arrives after the answer
    assert.deepEqual(av.spoken(), [ANSWER]);
    assert.equal(decisions(m, 'holding').length, 0);
});

test('someone still talking after the threshold: the filler is skipped, not said at their next pause', () => withTurn({ pauseMs: 100 }, async () => {
    const { m } = meeting({ chat: slowChat(1200) });
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    m.onSpeechOn('p2', 'Rui');
    await h.sleep(300); // past the 120 ms threshold
    m.onSpeechOff('p2', 'Rui'); // a pause at ~400 ms, long before the answer
    await m.chain;
    assert.deepEqual(av.spoken(), [ANSWER]);
}));

test('the answer ready while the filler plays waits for it to end: never sent over it, never cuts it', async () => {
    const { m } = meeting({ chat: slowChat(300) });
    const player = h.fakePlayer(m, { playMs: (k) => (k === 1 ? 700 : 20) });
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.deepEqual(player.spoken(), [PHRASE, ANSWER]);
    const [filler, answer] = player.log.filter((x) => x.type === 'speak');
    assert.ok(answer.at - filler.at >= 680, `answer sent ${answer.at - filler.at} ms after the filler started (it plays 700 ms)`);
    assert.equal(player.stops().length, 0, 'the filler was not stopped');
});
