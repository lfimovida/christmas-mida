import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import * as h from '../test-support/harness.mjs';

const meetings = [];
const create = (n) => {
    const uuid = h.uuidFor(n);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: crypto.randomUUID(), status: 'in_call_recording', liveAt: '2026-11-05T14:30:00Z' }, h.fakeDeps());
    m.save(); meetings.push(m);
    m.events = []; m.emit = (e) => m.events.push(e); m.sendState = () => { m.states = (m.states || 0) + 1; };
    return m;
};
after(() => meetings.forEach(m => m.close()));
const seg = (name, rel, text) => ({ participant: { name }, words: text.split(' ').map((t, i) => ({ text: t, start_timestamp: { relative: rel + i * 0.3 }, end_timestamp: { relative: rel + i * 0.3 + 0.2 } })) });

test('without live STT, the final Recall transcript becomes grouped transcript events and participants', () => {
    const m = create(9901);
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia'), seg('Ana', 1.2, 'a todos'), seg('Rui', 4, 'Olá Ana'), seg(h.lib.config.config.botName, 6, 'Estou a gravar')]);
    m.ingestFinalTranscript();
    assert.deepEqual(m.events.map((e) => [e.kind, e.speaker, e.text]), [['transcript', 'Ana', 'Bom dia a todos'], ['transcript', 'Rui', 'Olá Ana']]);
    assert.equal(m.events[0].at, '2026-11-05T14:30:00.000Z');
    assert.deepEqual([...m.participants.values()].sort(), ['Ana', 'Rui']);
    assert.equal(m.states, 1);
});

test('without live STT, a final-transcript time the platform cannot store does not stop the other lines', () => {
    const m = create(9903);
    // 9e12 s is past the JS Date range and 3e11 s lands in year 11533; both are also beyond any meeting
    // (LF-100703: unknown time). Each line is kept, sorted last, and takes the previous line's `at`.
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia'), seg('Eva', 9e12, 'fora'),
        seg('Zé', 3e11, 'ano'), seg('Rita', 10, 'Até já')]);
    assert.doesNotThrow(() => m.ingestFinalTranscript());
    assert.deepEqual(m.events.map((e) => [e.speaker, e.text, e.at]), [
        ['Ana', 'Bom dia', '2026-11-05T14:30:00.000Z'], ['Rita', 'Até já', '2026-11-05T14:30:10.000Z'],
        ['Eva', 'fora', '2026-11-05T14:30:10.000Z'], ['Zé', 'ano', '2026-11-05T14:30:10.000Z']]);
    assert.deepEqual(m.events.map((e) => e.rel), [0, 10, undefined, undefined]);
    assert.deepEqual([...m.participants.values()].sort(), ['Ana', 'Eva', 'Rita', 'Zé']);
    assert.equal(m.states, 1);
});

test('through the download path, an unstorable time neither reports a failed download nor skips save()', async () => {
    const m = create(9904);
    m.deps.fetchMedia = async () => new Response(JSON.stringify([seg('Ana', 0, 'Bom dia'), seg('Rui', 1e300, 'enorme')]), { status: 200 });
    await m.finish({ recordings: [{ media_shortcuts: { transcript: { data: { download_url: 'https://synthetic.invalid/transcript' } } } }] });
    assert.deepEqual(m.events.filter((e) => e.kind === 'error').map((e) => e.text), []);
    assert.deepEqual(m.events.filter((e) => e.kind === 'transcript').map((e) => e.text), ['Bom dia', 'enorme']);
    const saved = h.lib.store.readJson(m.sid, 'meta.json');
    assert.equal(saved.recallTranscript, true);
    assert.deepEqual(Object.values(saved.participants).sort(), ['Ana', 'Rui']);
});

test('with the real outbox, a line with no known time is delivered with the previous line\'s time, never its arrival time', async () => {
    const sent = [];
    const uuid = h.uuidFor(9905);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: crypto.randomUUID(), status: 'in_call_recording', liveAt: '2026-11-05T14:30:00Z',
        callbackUrl: 'https://platform.invalid/api/mida-meet', callbackToken: 'synthetic' }, h.fakeDeps({
        fetchCallback: async (url, options) => { if (url.endsWith('/events')) sent.push(...JSON.parse(options.body).events); return new Response('{"ok":true}', { status: 200 }); },
    }));
    m.save(); meetings.push(m);
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia'), seg('Eva', 9e12, 'fora')]);
    m.ingestFinalTranscript();
    await h.waitFor(() => sent.filter((e) => e.kind === 'transcript').length === 2, { what: 'events delivered' });
    const [ana, eva] = sent.filter((e) => e.kind === 'transcript');
    assert.deepEqual([ana.text, ana.at], ['Bom dia', '2026-11-05T14:30:00.000Z']);
    // LF-100703: the outbox stamps arrival time only when `at` is missing; it no longer is, so the page
    // (which orders by `at`) keeps the line where the transcript has it, not at the end of the meeting.
    assert.deepEqual([eva.text, eva.at, eva.rel], ['fora', '2026-11-05T14:30:00.000Z', undefined]);
});

test('LF-100703: with no timed line at all, an unknown-time line takes the meeting end, else its start', () => {
    const m = create(9906);
    m.meta.endedAt = '2026-11-05T15:00:00Z';
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', -5, 'negativo')]);
    m.ingestFinalTranscript();
    assert.deepEqual(m.events.map((e) => [e.text, e.at, e.rel]), [['negativo', '2026-11-05T15:00:00.000Z', undefined]]);

    const n = create(9907);
    h.lib.store.writeJson(n.sid, 'recall-final.json', [seg('Ana', -5, 'negativo')]);
    n.ingestFinalTranscript();
    assert.deepEqual(n.events.map((e) => e.at), ['2026-11-05T14:30:00.000Z']);
});

test('LF-100703: an `at` in year 1000 UTC is no time (it would be 0999 in Lisbon on the platform)', () => {
    const m = create(9908);
    // liveAt in year 1000; rel 5 is a valid time, but t0 + 5 s is 1000-01-01T00:00:05Z.
    m.meta.liveAt = '1000-01-01T00:00:00Z';
    m.meta.endedAt = '1000-01-01T01:00:00Z';
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 5, 'antigo')]);
    m.ingestFinalTranscript();
    assert.equal(m.events.length, 1);
    assert.doesNotMatch(String(m.events[0].at), /^1000-/);
});

test('when live STT already produced the transcript, nothing is duplicated', () => {
    const m = create(9902);
    h.lib.store.append(m.sid, 'live.jsonl', { rel: 1, speaker: 'Ana', text: 'Bom dia a todos' });
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia a todos')]);
    m.ingestFinalTranscript();
    assert.equal(m.events.length, 0);
});
