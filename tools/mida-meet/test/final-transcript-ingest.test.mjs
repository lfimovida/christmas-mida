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
    // Both are whole seconds, so they stay numbers whatever the final-transcript time policy is: 9e12 s is past
    // the JS Date range (RangeError in toISOString); 3e11 s is a valid Date in year 11533, which the platform's
    // DATETIME column cannot hold. Each line is kept, only its `at` is dropped.
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia'), seg('Eva', 9e12, 'fora'),
        seg('Zé', 3e11, 'ano'), seg('Rita', 10, 'Até já')]);
    assert.doesNotThrow(() => m.ingestFinalTranscript());
    assert.deepEqual(m.events.map((e) => [e.speaker, e.text, e.at]), [
        ['Ana', 'Bom dia', '2026-11-05T14:30:00.000Z'], ['Rita', 'Até já', '2026-11-05T14:30:10.000Z'],
        ['Zé', 'ano', undefined], ['Eva', 'fora', undefined]]);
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

test('with the real outbox, a line without `at` is delivered stamped with its arrival time, the valid one keeps its own', async () => {
    const sent = [], started = Date.now();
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
    // The platform (MidaMeetCallbackController) parses `at` and falls back to now() only when it cannot.
    assert.equal(eva.text, 'fora');
    assert.match(eva.at, /^[1-9]\d{3}-\d\d-\d\dT/);
    assert.ok(Date.parse(eva.at) >= started - 1000 && Date.parse(eva.at) <= Date.now());
});

test('when live STT already produced the transcript, nothing is duplicated', () => {
    const m = create(9902);
    h.lib.store.append(m.sid, 'live.jsonl', { rel: 1, speaker: 'Ana', text: 'Bom dia a todos' });
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia a todos')]);
    m.ingestFinalTranscript();
    assert.equal(m.events.length, 0);
});
