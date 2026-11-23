// LF-101019 (André 16/11: «slow on meetings»): on mixed meeting audio Azure only finalizes a phrase
// at a pause, up to ~30 s later. With MIDA_STT_EARLY_ANSWER=1 a «Mida, …» seen in a partial is answered
// as soon as its speaker stops (Recall speech_off); the final phrase then only feeds the transcript.
import { test, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
const { config } = await import('../lib/config.js');
const { earlyCandidate } = h.lib.meeting;

const meetings = [];
let n = 47000;
function meeting(overrides = {}) {
    const uuid = h.uuidFor(++n);
    const deps = h.fakeDeps(overrides);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), botId: 'synthetic-bot', status: 'in_call_recording', muted: false, proactive: false }, deps);
    meetings.push(m);
    m.emit = () => {};
    // Two synthetic participants, both talking over the whole test timeline.
    m.participants.set('7', 'Ana'); m.participants.set('8', 'Rui');
    m.intervals.push({ id: '7', s: 0, e: 1000 });
    m.checkpoints = [[0, 0]]; // audio sample → meeting time 1:1, so phrase times overlap as on a real call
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
const settle = async (m) => { await new Promise((r) => setTimeout(r, config.stt.earlyAnswerDelayMs + 30)); await m.chain; };
const decisions = (m) => h.lib.store.readJsonl(m.sid, 'decisions.jsonl');
const live = (m) => h.lib.store.readJsonl(m.sid, 'live.jsonl');
const flagBefore = { ...config.stt };
beforeEach(() => { config.stt.earlyAnswer = true; config.stt.earlyAnswerDelayMs = 10; });
after(() => { Object.assign(config.stt, flagBefore); meetings.forEach((m) => m.close()); });

test('earlyCandidate: a clear call with a request, never third person, bare name or a command', () => {
    assert.deepEqual(earlyCandidate('mida qual é o estado do processo da ana'), { text: 'mida qual é o estado do processo da ana', forceWeak: false });
    assert.deepEqual(earlyCandidate('olá mida podes ver o processo'), { text: 'olá mida podes ver o processo', forceWeak: false });
    // Mid-phrase in a long mixed segment: judged on the two words before her name, and LLM-checked.
    assert.deepEqual(earlyCandidate('bom dia a todos mida qual é o estado'), { text: 'a todos mida qual é o estado', forceWeak: true });
    for (const t of ['a mida disse que vamos', 'eu falei com a mida ontem sobre isso', 'mida', 'mida qual', 'mida silêncio', 'hoje está calor', 'a média do mês']) {
        assert.equal(earlyCandidate(t), null, t);
    }
});

test('flag off: partials never start an early answer (the recognizer still feeds them to turn-taking)', async () => {
    config.stt.earlyAnswer = false;
    const { m } = meeting();
    m.onPartial({ text: 'mida qual é o estado do processo', offsetSec: 0, durationSec: 2 });
    assert.equal(m.early, null);
    let got;
    m.deps.createRecognizer = (opts) => { got = opts; return { push() {}, close() {} }; };
    m.onAudio({ buffer: Buffer.alloc(320).toString('base64'), timestamp: { relative: 1 } });
    // Since main's LF-100584 the partial callback is always wired (someone-is-speaking for turn-taking);
    // with the flag off it must not arm the early path.
    assert.equal(typeof got.onPartial, 'function');
    got.onPartial({ text: 'mida qual é o estado do processo', offsetSec: 0, durationSec: 2 });
    assert.equal(m.early, null);
});

test('answered when the speaker stops, before the final; the final then only feeds the transcript', async () => {
    const { m, deps } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    assert.equal(av.spoken().length, 0, 'not on the partial itself');
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde']);
    assert.ok(decisions(m).some((d) => d.kind === 'addressed' && d.early === true));
    assert.ok(decisions(m).some((d) => d.kind === 'timing' && d.stage === 'early'));
    assert.equal(live(m).filter((l) => !l.mida).length, 0, 'the partial is not a transcript line');

    await m.onFinal({ text: 'Mida, o que cobre o seguro de saúde? E já agora outra coisa.', offsetSec: 4, durationSec: 9 });
    await m.chain;
    assert.equal(av.spoken().length, 1, 'never answered twice');
    assert.deepEqual(live(m).filter((l) => !l.mida).map((l) => l.text), ['Mida, o que cobre o seguro de saúde? E já agora outra coisa.']);
    assert.equal(deps.chat.calls.filter((c) => c.sys.startsWith('Numa reunião em português está presente uma assistente')).length, 0, 'a clear call skips the LLM wake check');
});

test('a final that arrives first cancels the early answer: one normal reply', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    await m.onFinal({ text: 'Mida, o que cobre o seguro de saúde?', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    assert.ok(!decisions(m).some((d) => d.early));
});

test('another participant stopping does not fire it; third person never does', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Rui');
    await settle(m);
    assert.equal(av.spoken().length, 0);
    m.early = null;
    m.onPartial({ text: 'eu falei com a mida ontem sobre isso', offsetSec: 20, durationSec: 3 });
    assert.equal(m.early, null);
});

test('mid-phrase call goes through the LLM wake check, as a mid-sentence wake word does today', async () => {
    const { m, deps } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'bom dia a todos mida qual é o estado', offsetSec: 30, durationSec: 6 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.equal(deps.chat.calls.filter((c) => c.sys.startsWith('Numa reunião em português está presente uma assistente')).length, 1);
    assert.equal(av.spoken().length, 1);
});

test('silence/cancel drops a pending early request', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Ana');
    m.cancelSpeech();
    await settle(m);
    assert.equal(av.spoken().length, 0);
    assert.equal(m.early, null);
});

// ---- review round 1 (#1388: t44 a2, t3y a1) ----
const wakeCalls = (deps) => deps.chat.calls.filter((c) => c.sys.startsWith('Numa reunião em português está presente uma assistente'));

test('t44: a second call before the first final does not make the first final answer again', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    m.onPartial({ text: 'mida e o seguro de vida', offsetSec: 20, durationSec: 2 });
    await m.onFinal({ text: 'Mida, o que cobre o seguro de saúde?', offsetSec: 4, durationSec: 3 });
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde']);
});

test('t44: a final split by Azure is matched by time: neither part answers again', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'bom dia a todos mida qual é o estado', offsetSec: 30, durationSec: 6 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.equal(av.spoken().length, 1);
    await m.onFinal({ text: 'Bom dia a todos.', offsetSec: 30, durationSec: 2.5 });
    await m.onFinal({ text: 'Mida, qual é o estado?', offsetSec: 32.5, durationSec: 3.5 });
    await m.chain;
    assert.equal(av.spoken().length, 1);
    assert.deepEqual(live(m).filter((l) => !l.mida).map((l) => l.text), ['Bom dia a todos.', 'Mida, qual é o estado?']);
});

test('t3y: a revised partial that no longer calls Mida drops the pending request', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro', offsetSec: 4, durationSec: 2 });
    m.onPartial({ text: 'a média o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.equal(av.spoken().length, 0);
    assert.equal(m.early, null);
});

test('t3y: the partial must be stable after speech_off; a change re-arms and the fuller text is answered once', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre', offsetSec: 4, durationSec: 1.5 });
    m.maybeAnswerEarly('Ana');
    await new Promise((r) => setTimeout(r, config.stt.earlyAnswerDelayMs / 2));
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    await settle(m);
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde']);
});

test('t3y: partial that keeps changing past the max wait is dropped; the final answers', async () => {
    config.stt.earlyAnswerMaxWaitMs = 30;
    try {
        const { m } = meeting();
        const av = avatar(m);
        m.onPartial({ text: 'mida o que cobre', offsetSec: 4, durationSec: 1.5 });
        m.maybeAnswerEarly('Ana');
        for (const t of ['mida o que cobre o', 'mida o que cobre o seguro', 'mida o que cobre o seguro de', 'mida o que cobre o seguro de saúde']) {
            await new Promise((r) => setTimeout(r, 8));
            m.onPartial({ text: t, offsetSec: 4, durationSec: 3 });
        }
        await settle(m);
        assert.equal(av.spoken().length, 0);
        await m.onFinal({ text: 'Mida, o que cobre o seguro de saúde?', offsetSec: 4, durationSec: 3 });
        await m.chain;
        assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?']);
    } finally { config.stt.earlyAnswerMaxWaitMs = flagBefore.earlyAnswerMaxWaitMs; }
});

test('t3y: a truncated request answered early does not swallow the full question in the final', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre', offsetSec: 4, durationSec: 1.5 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre']);
    await m.onFinal({ text: 'Mida, o que cobre o seguro de saúde da Ana?', offsetSec: 4, durationSec: 4 });
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre', 'Resposta: o que cobre o seguro de saúde da Ana?']);
});

test('t3y MED: an early path the wake check rejects leaves the final to be judged (also when it arrives mid-check)', async () => {
    const chat = h.fakeChat();
    const wrapped = async (messages, opts) => {
        const user = messages.at(-1).content;
        if (messages[0].content.startsWith('Numa reunião') && user.includes('"a todos mida')) { chat.calls.push({ sys: messages[0].content.slice(0, 60), user }); await new Promise((r) => setTimeout(r, 40)); return { addressed: false }; }
        return chat(messages, opts);
    };
    wrapped.calls = chat.calls;
    const { m, deps } = meeting({ chat: wrapped });
    const av = avatar(m);
    m.onPartial({ text: 'bom dia a todos mida qual é o estado', offsetSec: 30, durationSec: 6 });
    m.maybeAnswerEarly('Ana');
    await new Promise((r) => setTimeout(r, config.stt.earlyAnswerDelayMs + 15)); // early check in flight
    await m.onFinal({ text: 'Bom dia a todos, Mida, qual é o estado?', offsetSec: 30, durationSec: 6 });
    await new Promise((r) => setTimeout(r, 80));
    await m.chain;
    assert.equal(wakeCalls(deps).length, 2, 'early window rejected, then the full final judged');
    assert.deepEqual(av.spoken(), ['Resposta: Bom dia a todos, Mida, qual é o estado?'], 'answered from the final (a mention keeps its whole phrase, as on main)');
    assert.equal(live(m).filter((l) => !l.mida).length, 1, 'the final is one transcript line');
});

test('t3y LOW: the same speaker talking again inside the wait cancels the timer', async () => {
    const { m } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'mida o que cobre o seguro de saúde', offsetSec: 4, durationSec: 3 });
    m.maybeAnswerEarly('Ana');
    m.onRecallEvent({ event: 'participant_events.speech_on', data: { data: { participant: { id: 7, name: 'Ana' }, timestamp: { relative: 8 } } } });
    await settle(m);
    assert.equal(av.spoken().length, 0);
    // Her next speech_off arms it again (the handler calls maybeAnswerEarly). Since main's LF-100584 Mida
    // then also waits for a real pause (turn.pauseMs) before she speaks.
    m.onRecallEvent({ event: 'participant_events.speech_off', data: { data: { participant: { id: 7, name: 'Ana' }, timestamp: { relative: 9 } } } });
    await new Promise((r) => setTimeout(r, config.turn.pauseMs + config.stt.earlyAnswerDelayMs + 200));
    await m.chain;
    assert.equal(av.spoken().length, 1);
});

// ---- review round 2 (#1388: t3y a1 MED/LOW, t44 a2 LOW) ----
test('t3y: a final that adds a name (or a number) to the answered request is answered again', async () => {
    for (const final of ['Mida, qual é o estado do processo da Joana?', 'Mida, qual é o estado do processo 1588?']) {
        const { m } = meeting();
        const av = avatar(m);
        m.onPartial({ text: 'mida qual é o estado do processo', offsetSec: 4, durationSec: 2 });
        m.maybeAnswerEarly('Ana');
        await settle(m);
        await m.onFinal({ text: final, offsetSec: 4, durationSec: 3 });
        await m.chain;
        assert.deepEqual(av.spoken(), ['Resposta: qual é o estado do processo', `Resposta: ${final.replace(/^Mida, /, '')}`], final);
        assert.ok(decisions(m).some((d) => d.kind === 'early-final-answered'));
    }
});

test('t44: a final swallowed as a repeat leaves a decision row (no platform event)', async () => {
    const { m } = meeting();
    const events = [];
    m.emit = (ev) => events.push(ev);
    avatar(m);
    m.onPartial({ text: 'mida qual é o estado do processo', offsetSec: 4, durationSec: 2 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    await m.onFinal({ text: 'Mida, qual é o estado do processo, por favor?', offsetSec: 4, durationSec: 3 });
    await m.chain;
    assert.equal(decisions(m).filter((d) => d.kind === 'early-final-skipped').length, 1);
    assert.ok(!events.some((e) => e.kind === 'decision' && /early-final/.test(e.decision)));
});

test('t3y LOW: the fired list is pruned when a new early answer fires, not only on a final', async () => {
    const { m } = meeting();
    avatar(m);
    m.earlyFired.push({ offsetSec: 1, s: 1, e: 2, words: ['x'], state: 'answered', finals: [], at: Date.now() - 121000 });
    m.onPartial({ text: 'mida qual é o estado do processo', offsetSec: 4, durationSec: 2 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.deepEqual(m.earlyFired.map((f) => f.offsetSec), [4]);
});

// ---- review round 3 (#1390: t3y a1 HIGH) ----
test('t3y: a mid-phrase early answer is not answered again by its whole (unsplit) final', async () => {
    const { m, deps } = meeting();
    const av = avatar(m);
    m.onPartial({ text: 'bom dia a todos mida qual é o estado', offsetSec: 30, durationSec: 6 });
    m.maybeAnswerEarly('Ana');
    await settle(m);
    assert.equal(av.spoken().length, 1);
    await m.onFinal({ text: 'Bom dia a todos, Mida, qual é o estado?', offsetSec: 30, durationSec: 6 });
    await m.chain;
    assert.equal(av.spoken().length, 1, 'spoken once');
    assert.ok(decisions(m).some((d) => d.kind === 'early-final-skipped'));
    // ... but a name added after her name in the same kind of phrase is answered again
    await m.onFinal({ text: 'Bom dia a todos, Mida, qual é o estado do processo da Joana?', offsetSec: 31, durationSec: 6 });
    await m.chain;
    assert.equal(av.spoken().length, 2);
    assert.ok(wakeCalls(deps).length >= 1);
});
