// LF-101018 (André 16/11: «slow on meetings»): every answer leaves one `timing` row per stage in
// decisions.jsonl (heard, wake_check, platform, answer_text, speech), so a real meeting tells where the
// seconds go. Measuring only: no platform event, the same spoken reply, the admin list unchanged.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';
const { meetingPage } = await import('../lib/admin.js');

const meetings = [];
let n = 46000;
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
function avatar(m) {
    const messages = [];
    const ws = { readyState: 1, send(raw) {
        const msg = JSON.parse(raw); messages.push(msg);
        if (msg.type === 'speak') queueMicrotask(() => m.onAvatarMessage({ type: 'ended', id: msg.id, outcome: 'completed' }, ws));
    }, close() {} };
    m.addAvatar(ws);
    return { spoken: () => messages.filter((x) => x.type === 'speak').map((x) => x.text) };
}
const timings = (m) => h.lib.store.readJsonl(m.sid, 'decisions.jsonl').filter((d) => d.kind === 'timing');
const handled = (extra = {}) => ({ handled: true, reply: '', links: [], awaitingConfirmation: false, expiresAt: null, executed: [], reason: null, ...extra });

test('a KB answer records heard → answer_text (kb + llm) → speech (tts, audio sent, playback)', async () => {
    const { m, events } = meeting();
    const av = avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?', 10, 12.5);
    await m.chain;
    assert.deepEqual(av.spoken(), ['Resposta: o que cobre o seguro de saúde?'], 'same reply as without timings');
    const t = timings(m);
    assert.deepEqual(t.map((x) => x.stage), ['heard', 'answer_text', 'speech']);
    const [heard, text, speech] = t;
    assert.equal(heard.speech_start_rel, 10);
    assert.equal(heard.speech_end_rel, 12.5);
    assert.equal(typeof heard.heard_at_ms, 'number');
    assert.equal(text.path, 'kb');
    for (const k of ['kb_ms', 'llm_ms', 'heard_to_text_ms']) assert.ok(Number.isInteger(text[k]) && text[k] >= 0, k);
    for (const k of ['tts_ms', 'playback_ms', 'heard_to_audio_sent_ms', 'audio_sent_ms']) assert.ok(Number.isInteger(speech[k]) && speech[k] >= 0, k);
    assert.equal(speech.outcome, 'completed');
    assert.ok(speech.heard_to_audio_sent_ms >= text.heard_to_text_ms);
    assert.ok(!events.some((e) => e.kind === 'decision' && e.decision === 'timing'), 'no platform event for timings');
    assert.ok(!t.some((x) => 'text' in x), 'timings carry no transcript text');
});

test('the platform path records platform_ms, and an utterance without the wake word records nothing', async () => {
    const ask = async () => handled({ reply: 'Criei a lead.' });
    const { m } = meeting({ askPlatformAssistant: ask });
    avatar(m);
    await m.handleUtterance('Ana', 'Hoje está calor.');
    assert.equal(timings(m).length, 0);
    await m.handleUtterance('Ana', 'Mida, cria uma lead para o João Teste.');
    await m.chain;
    const t = timings(m);
    assert.deepEqual(t.map((x) => x.stage), ['heard', 'platform', 'speech']);
    assert.equal(t[1].handled, true);
    assert.ok(Number.isInteger(t[1].platform_ms));
});

test('the admin page lists the same decisions with or without timing rows', async () => {
    const { m } = meeting();
    avatar(m);
    await m.handleUtterance('Ana', 'Mida, o que cobre o seguro de saúde?');
    await m.chain;
    assert.ok(timings(m).length > 0);
    assert.doesNotMatch(meetingPage(m), /timing/);
});
