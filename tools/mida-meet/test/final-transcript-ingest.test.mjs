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

test('when live STT already produced the transcript, nothing is duplicated', () => {
    const m = create(9902);
    h.lib.store.append(m.sid, 'live.jsonl', { rel: 1, speaker: 'Ana', text: 'Bom dia a todos' });
    h.lib.store.writeJson(m.sid, 'recall-final.json', [seg('Ana', 0, 'Bom dia a todos')]);
    m.ingestFinalTranscript();
    assert.equal(m.events.length, 0);
});
