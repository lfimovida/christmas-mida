import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';

const meetings = [];
let n = 1100;
function meeting(overrides = {}) {
    const uuid = h.uuidFor(++n);
    const deps = h.fakeDeps(overrides);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false }, deps);
    meetings.push(m);
    const events = [];
    m.emit = (event) => events.push(event);
    return { m, deps, events };
}
after(() => meetings.forEach((m) => m.close()));
const deferred = () => { let resolve; const promise = new Promise((r) => { resolve = r; }); return { promise, resolve }; };
const midaLines = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl').filter((l) => l.mida);
function avatar(m, outcome = 'completed') {
    const messages = [];
    const ws = { readyState: 1, send(raw) {
        const msg = JSON.parse(raw); messages.push(msg);
        if (msg.type === 'speak' && outcome) queueMicrotask(() => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome }, ws));
    }, close() {} };
    m.addAvatar(ws);
    return { ws, messages };
}

test('mute preserves human transcript and blocks KB, LLM, TTS, chat and new speech', async () => {
    let kb = 0, llm = 0, tts = 0;
    const { m } = meeting({ searchKb: async () => { kb++; return []; }, chat: async () => { llm++; return 'answer'; }, tts: async () => { tts++; return h.fakeTts('answer'); } });
    const av = avatar(m);
    m.silence('Ana');
    await m.handleUtterance('Ana', 'Mida, responde.');
    await m.handleUtterance('Ana', 'Nida, responde.');
    await m.enqueueSpeak('forbidden');
    m.enqueueAnswer('Ana', 'forbidden');
    await m.judge();
    assert.deepEqual([kb, llm, tts], [0, 0, 0]);
    assert.equal(av.messages.filter((x) => x.type === 'speak').length, 0);
    assert.equal(h.lib.store.readJsonl(m.sid, 'live.jsonl').length, 2);
    assert.equal(midaLines(m).length, 0);
});

test('silence while searching cancels the answer before LLM; explicit resume works', async () => {
    const gate = deferred(); let llm = 0;
    const { m } = meeting({ searchKb: () => gate.promise, chat: async () => { llm++; return 'late answer'; } });
    const av = avatar(m);
    m.enqueueAnswer('Ana', 'question');
    const pending = m.chain;
    await h.sleep(0);
    m.silence('Ana');
    gate.resolve([]); await pending;
    assert.equal(llm, 0);
    await m.handleUtterance('Ana', 'Mida, podes falar.');
    await m.chain;
    assert.equal(m.meta.muted, false);
    assert.equal(av.messages.filter((x) => x.type === 'speak').at(-1).text, 'Obrigada, estou de volta.');
    assert.equal(midaLines(m).length, 1);
});

test('silence during LLM invalidates both active and queued answers across resume', async () => {
    const gate = deferred(); let llm = 0;
    const { m } = meeting({ chat: async () => { llm++; return gate.promise; } });
    const av = avatar(m);
    m.enqueueAnswer('Ana', 'first'); m.enqueueAnswer('Ana', 'second');
    const pending = m.chain; await h.sleep(0);
    m.silence('Ana'); m.resume('Ana'); await m.chain;
    gate.resolve('late answer'); await pending;
    assert.equal(llm, 1);
    assert.deepEqual(av.messages.filter((x) => x.type === 'speak').map((x) => x.text), ['Obrigada, estou de volta.']);
});

test('silence during weak wake confirmation cannot enqueue a stale answer after resume', async () => {
    const gate = deferred();
    const { m } = meeting({ chat: () => gate.promise });
    const av = avatar(m);
    const pending = m.handleUtterance('Ana', 'Nida, responde.');
    await h.sleep(0); m.silence('Ana'); m.resume('Ana'); await m.chain;
    gate.resolve({ addressed: true }); await pending; await m.chain;
    assert.equal(av.messages.filter((x) => x.type === 'speak').length, 1);
});

test('silence aborts in-flight TTS and late synthesis never reaches the avatar', async () => {
    const gate = deferred(); let signal;
    const { m } = meeting({ tts: (_text, opts) => { signal = opts.signal; return gate.promise; } });
    const av = avatar(m);
    const pending = m.enqueueSpeak('pending'); await h.sleep(0);
    m.silence('Ana'); assert.equal(signal.aborted, true);
    gate.resolve(await h.fakeTts('pending')); await pending;
    assert.equal(av.messages.filter((x) => x.type === 'speak').length, 0);
    assert.equal(midaLines(m).length, 0);
});

test('mute interrupts active playback, releases queue and does not mark speech as heard', async () => {
    const { m } = meeting(); const av = avatar(m, null);
    const pending = m.enqueueSpeak('interrupted');
    await h.waitFor(() => m.speakDone);
    m.silence('Ana'); await pending;
    assert.ok(av.messages.some((x) => x.type === 'stop'));
    assert.equal(midaLines(m).length, 0);
    m.onAvatarMessage({ type: 'ended', id: 1, outcome: 'completed' }, av.ws);
    assert.equal(midaLines(m).length, 0);
});

test('meeting end cancels greeting, queued answers and synthesis without losing human transcript', async () => {
    const gate = deferred(); const { m } = meeting({ tts: () => gate.promise });
    const av = avatar(m);
    m.maybeGreet(); assert.ok(m.greetTimer);
    await m.handleUtterance('Ana', 'Uma decisão sintética.');
    const pending = m.enqueueSpeak('pending'); await h.sleep(0);
    m.onStatus('call_ended');
    assert.equal(m.greetTimer, null);
    gate.resolve(await h.fakeTts('pending')); await pending;
    await m.handleUtterance('Ana', 'Mida, responde depois do fim.'); await m.chain;
    assert.equal(av.messages.filter((x) => x.type === 'speak').length, 0);
    assert.equal(h.lib.store.readJsonl(m.sid, 'live.jsonl').filter((l) => !l.mida).length, 2);
});

test('proactive LLM result is discarded after mute and explicit resume', async () => {
    const gate = deferred(); const { m, deps } = meeting({ chat: () => gate.promise });
    m.meta.proactive = true;
    const pending = m.judge(); await h.sleep(0); m.silence('Ana');
    // Resume state only, so this fixture does not start another TTS.
    m.meta.muted = false;
    gate.resolve({ speak: true, confidence: 1, message: 'stale hint' }); await pending;
    assert.equal(deps.recall.calls.chat.length, 0);
    assert.equal(midaLines(m).length, 0);
});

for (const outcome of ['completed', 'refused', 'failed', 'interrupted', undefined]) {
    test(`playback ${outcome ?? 'legacy-unconfirmed'} records only completed voice`, async () => {
        const { m, events } = meeting(); avatar(m, outcome ?? 'legacy');
        await m.enqueueSpeak('synthetic answer');
        assert.equal(midaLines(m).length, outcome === 'completed' ? 1 : 0);
        assert.equal(events.filter((e) => e.kind === 'mida_said').length, outcome === 'completed' ? 1 : 0);
        if (outcome !== 'completed') assert.ok(events.some((e) => e.kind === 'error' && /audio playback/.test(e.text)));
    });
}

test('SDK timeout and error release the queue so the next answer completes', async () => {
    let calls = 0;
    const { m, events } = meeting({ tts: async (text) => { if (++calls <= 2) throw new Error(calls === 1 ? 'TTS timeout' : 'TTS error'); return h.fakeTts(text); } });
    avatar(m);
    m.enqueueSpeak('timeout'); m.enqueueSpeak('error'); await m.enqueueSpeak('next');
    assert.deepEqual(midaLines(m).map((l) => l.text), ['next']);
    assert.equal(events.filter((e) => e.kind === 'error').length, 2);
});

test('avatar disconnect settles active playback without recording it', async () => {
    const { m } = meeting(); const av = avatar(m, null);
    const pending = m.enqueueSpeak('pending'); await h.waitFor(() => m.speakDone);
    m.removeAvatar(av.ws); await pending;
    assert.equal(midaLines(m).length, 0);
});

test('silence and immediate resume cannot let old playback clear the new completion', async () => {
    const { m } = meeting(); const av = avatar(m, null);
    const old = m.enqueueSpeak('old'); await h.waitFor(() => m.speakDone);
    m.silence('Ana'); m.resume('Ana');
    const next = m.chain;
    await h.waitFor(() => av.messages.some((x) => x.type === 'speak' && x.id === 2));
    m.onAvatarMessage({ type: 'ended', id: 1, outcome: 'completed' }, av.ws);
    assert.equal(m.speakDone.id, 2);
    m.onAvatarMessage({ type: 'ended', id: 2, outcome: 'completed' }, av.ws);
    await Promise.all([old, next]);
    assert.deepEqual(midaLines(m).map((l) => l.text), ['Obrigada, estou de volta.']);
});

for (const outcomes of [['refused', 'completed'], ['refused', 'failed']]) {
    test(`two avatars acknowledge ${outcomes.join('/')} without a false failure/success`, async () => {
        const { m } = meeting(); avatar(m, outcomes[0]); avatar(m, outcomes[1]);
        await m.enqueueSpeak('shared');
        assert.equal(midaLines(m).length, outcomes.includes('completed') ? 1 : 0);
    });
}

test('missing playback acknowledgement times out, stops audio and releases next answer', async () => {
    const { m, events } = meeting(); const av = avatar(m, null);
    await m.enqueueSpeak('unconfirmed');
    assert.equal(midaLines(m).length, 0);
    assert.ok(events.some((e) => e.kind === 'error' && /playback timeout/.test(e.text)));
    assert.ok(av.messages.some((x) => x.type === 'stop'));
    m.removeAvatar(av.ws); avatar(m);
    await m.enqueueSpeak('next');
    assert.deepEqual(midaLines(m).map((l) => l.text), ['next']);
});

for (const status of ['call_ended', 'fatal', 'cancelled']) {
    test(`terminal ${status} invalidates queued answers before a pending KB result reaches LLM`, async () => {
        const gate = deferred(); let calls = 0;
        const { m } = meeting({ searchKb: () => gate.promise, chat: async () => { calls++; return 'late'; } });
        const av = avatar(m);
        m.enqueueAnswer('Ana', 'first'); m.enqueueAnswer('Ana', 'queued');
        const pending = m.chain; await h.sleep(0); m.onStatus(status);
        gate.resolve([]); await pending;
        assert.equal(calls, 0);
        assert.equal(av.messages.filter((x) => x.type === 'speak').length, 0);
    });
}

test('terminal STT flush preserves the final human phrase with the old clock but no reply', async () => {
    let callbacks; let closed = false; let llm = 0;
    const { m } = meeting({ createRecognizer: (opts) => { callbacks = opts; return { push() {}, close() { closed = true; } }; }, chat: async () => { llm++; return 'late'; } });
    m.onAudio({ buffer: Buffer.alloc(32000).toString('base64'), timestamp: { relative: 55 } });
    m.onStatus('call_ended'); assert.equal(closed, true);
    callbacks.onFinal({ text: 'Mida, última frase sintética.', offsetSec: 0, durationSec: 1 });
    await h.sleep(0);
    const [line] = h.lib.store.readJsonl(m.sid, 'live.jsonl');
    assert.equal(line.rel, 55); assert.equal(line.end, 56);
    assert.equal(llm, 0);
});

test('signed audio websocket loss and reconnection keep the same bot and restart STT', async () => {
    const platform = await h.fakePlatform(); const recall = h.fakeRecall();
    const w = await h.startWorker(h.fakeDeps({ recall }));
    const uuid = h.uuidFor(1200);
    let socket;
    const open = async (m) => {
        socket = new WebSocket(`${w.wsBase}/ws/recall?sid=${m.sid}&generation=${m.meta.generation}`, { headers: h.signedRecallHeaders() });
        await new Promise((resolve, reject) => { socket.once('open', resolve); socket.once('error', reject); });
        return socket;
    };
    try {
        const created = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
        const m = w.worker.byUuid(uuid);
        await open(m);
        const audio = (relative, text) => JSON.stringify({ event: 'audio_mixed_raw.data', data: { bot: { id: created.json.bot_id }, data: { timestamp: { relative }, buffer: Buffer.concat([h.MARKER, Buffer.from(text)]).toString('base64') } } });
        socket.send(audio(1, 'first synthetic phrase'));
        await h.waitFor(() => m.recognizer); const recognizer = m.recognizer;
        socket.close(); await h.waitFor(() => m.audioDisconnected);
        assert.equal(m.recognizer, null); assert.equal(recognizer.closed, true);
        await m.outbox.drained();
        assert.ok(platform.events(uuid, 'error').some((e) => /audio websocket disconnected/.test(e.text)));
        await open(m); socket.send(audio(40, 'second synthetic phrase'));
        await h.waitFor(() => m.recognizer && m.recognizer !== recognizer);
        await h.waitFor(() => h.lib.store.readJsonl(m.sid, 'live.jsonl').some((l) => l.text === 'second synthetic phrase'));
        assert.equal(h.lib.store.readJsonl(m.sid, 'live.jsonl').find((l) => l.text === 'second synthetic phrase').rel, 40);
        await m.outbox.drained();
        assert.equal(m.meta.botId, created.json.bot_id); assert.equal(recall.calls.create.length, 1);
        assert.ok(platform.events(uuid, 'decision').some((e) => /audio-restored/.test(e.text)));
        const retry = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
        assert.equal(retry.json.bot_id, created.json.bot_id); assert.equal(recall.calls.create.length, 1);
    } finally {
        socket?.terminate(); await w.worker.close(); await platform.close();
    }
});
