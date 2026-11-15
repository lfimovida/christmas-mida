import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import * as h from '../test-support/harness.mjs';
import { authorizationValid, requireAuthorization, syntheticAuthorization, PROVIDER_CAPTURE_HOLD } from '../lib/authorization.js';
import * as recallTransport from '../lib/recall.js';

const meetings = [];
const create = (n, overrides = {}) => {
    const uuid = h.uuidFor(n);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: crypto.randomUUID(), status: 'in_call_recording', ...overrides }, h.fakeDeps());
    m.save(); meetings.push(m); return m;
};
after(() => meetings.forEach(m => m.close()));

test('real transport cannot be enabled by a payload, environment or stored valid claim', () => {
    const meta = { generation: crypto.randomUUID() };
    meta.authorization = syntheticAuthorization(meta.generation);
    assert.equal(authorizationValid(meta), false);
    assert.throws(() => requireAuthorization(meta), { status: 423, code: PROVIDER_CAPTURE_HOLD });
    let called = false;
    const original = globalThis.fetch;
    globalThis.fetch = () => { called = true; throw Error('must not reach transport'); };
    try {
        assert.throws(() => recallTransport.createBot({ syntheticOnly: true, authorization: meta.authorization }), { status: 423, code: PROVIDER_CAPTURE_HOLD });
        assert.equal(called, false);
    } finally { globalThis.fetch = original; }
});

test('default worker rejects HTTP creation and standalone/invite launch before provider call', async () => {
    const deps = h.fakeDeps({ syntheticOnly: false });
    const w = await h.startWorker(deps);
    try {
        const uuid = h.uuidFor(9801), platform = { callbackUrl: () => 'http://127.0.0.1:9/api/mida-meet' };
        const response = await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { authorization: { status: 'valid' }, syntheticOnly: true }));
        assert.equal(response.status, 423);
        assert.equal(response.json.error_code, PROVIDER_CAPTURE_HOLD);
        assert.equal(response.json.authorization_status, 'pending');
        await assert.rejects(w.worker.launchMeeting({ meetingUrl: 'https://zoom.us/j/100', gpu: true }), { status: 423 });
        assert.equal(deps.recall.calls.create.length, 0);
    } finally { await w.worker.close(); }
});

test('managed synthetic authorization needs current generation and explicit evidence', () => {
    const m = create(9802);
    m.setAuthorization({ status: 'pending', generation: m.meta.generation });
    assert.equal(m.avatarAllowed(), false);
    assert.throws(() => m.setAuthorization({ status: 'valid', generation: crypto.randomUUID(), evidenceRef: 'fixture' }));
    assert.throws(() => m.setAuthorization({ status: 'valid', generation: m.meta.generation }));
    m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'offline evidence: São João', participantIds: ['human-1'] });
    assert.equal(m.avatarAllowed(), true);
    const stored = h.lib.store.readJson(m.sid, 'meta.json').authorization;
    assert.match(stored.evidenceHash, /^[a-f0-9]{64}$/);
    assert.ok(!JSON.stringify(stored).includes('São João'), 'no personal evidence text stored');
    assert.equal(stored.generation, m.meta.generation);
});

test('pending, refused and revoked prevent transcription, speech, reports and recovery', async () => {
    for (const [i, status] of ['pending', 'refused', 'revoked'].entries()) {
        const m = create(9810 + i);
        let reports = 0, media = 0;
        m.deps.generateReport = async () => { reports++; throw Error('must not run'); };
        m.deps.fetchMedia = async () => { media++; throw Error('must not run'); };
        m.setAuthorization({ status, generation: m.meta.generation });
        m.onAudio({ buffer: Buffer.alloc(320).toString('base64') });
        m.onRecallEvent({ event: 'transcript.data', data: { data: { words: [{ text: 'private' }] } } });
        await m.onFinal({ text: 'private', offsetSec: 0, durationSec: 1 });
        await m.handleUtterance('Pessoa', 'Mida, private');
        await m.enqueueSpeak('private');
        await m.poll(); await m.finish({ recordings: [] }); await m.makeReport('test');
        assert.equal(m.deps.createRecognizer.created.length, 0);
        assert.deepEqual(h.lib.store.readJsonl(m.sid, 'live.jsonl'), []);
        assert.deepEqual(h.lib.store.readJsonl(m.sid, 'recall.jsonl'), []);
        assert.equal(reports + media, 0);
        if (status !== 'pending') assert.throws(() => m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'stale' }));
        const resumed = new h.lib.meeting.Meeting(h.lib.store.readJson(m.sid, 'meta.json'), h.fakeDeps());
        meetings.push(resumed);
        assert.equal(resumed.state().authorization.status, status);
        assert.equal(resumed.avatarAllowed(), false);
    }
});

test('uncovered participant closes local media before speech, even outside a join event', () => {
    const m = create(9820);
    m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'synthetic check', participantIds: ['human-1'] });
    m.onAudio({ buffer: Buffer.alloc(320).toString('base64') });
    const recognizer = m.recognizer;
    let closed = false;
    m.audioSockets.add({ close: () => { closed = true; } });
    m.onRecallEvent({ event: 'participant_events.speech_on', data: { data: { participant: { id: 'late-2', name: 'Nome não é consentimento' } } } });
    assert.equal(m.meta.authorization.status, 'pending');
    assert.equal(recognizer.closed, true);
    assert.equal(closed, true);
    assert.equal(m.audioSockets.size, 0);
    assert.deepEqual(h.lib.store.readJsonl(m.sid, 'live.jsonl'), []);
    assert.equal(h.lib.store.readJson(m.sid, 'meta.json').authorization.reason, 'uncovered_participant');
});

test('an uncovered participant still closes processing when the event name is missing or not a string', () => {
    for (const [n, event] of [[9830, undefined], [9831, 7]]) {
        const m = create(n);
        m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'synthetic check', participantIds: ['human-1'] });
        m.onRecallEvent({ event, data: { data: { participant: { id: 'late-3', name: 'Participante sintético' } } } });
        assert.equal(m.meta.authorization.status, 'pending', `event=${event}`);
        assert.equal(h.lib.store.readJson(m.sid, 'meta.json').authorization.reason, 'uncovered_participant');
    }
});

test('restart rechecks managed valid evidence and never resumes default real processing', async () => {
    const m = create(9821);
    m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'synthetic check', participantIds: ['human-1'] });
    const saved = h.lib.store.readJson(m.sid, 'meta.json'); m.close();
    const deps = h.fakeDeps({ syntheticOnly: false });
    const resumed = new h.lib.meeting.Meeting(saved, deps); meetings.push(resumed);
    await resumed.poll();
    resumed.onAudio({ buffer: 'AAAA' });
    assert.equal(resumed.state().authorization.status, 'pending');
    assert.equal(resumed.state().authorization.provider_capture_held, true);
    assert.equal(deps.createRecognizer.created.length, 0);
    assert.equal(h.lib.store.readJson(resumed.sid, 'meta.json').authorization.reason, 'restart_reverification_required');
});

test('a persistence error blocks in memory and restart does not reuse previous managed approval', () => {
    const m = create(9822);
    m.setAuthorization({ status: 'valid', generation: m.meta.generation, evidenceRef: 'synthetic check', participantIds: ['human-1'] });
    const save = m.save;
    m.save = () => { throw Error('synthetic disk failure'); };
    assert.throws(() => m.setAuthorization({ status: 'revoked', generation: m.meta.generation }), /disk failure/);
    assert.equal(m.avatarAllowed(), false);
    m.save = save;
    const resumed = new h.lib.meeting.Meeting(h.lib.store.readJson(m.sid, 'meta.json'), h.fakeDeps()); meetings.push(resumed);
    assert.equal(resumed.avatarAllowed(), false);
});

test('a late report result is discarded after revocation', async () => {
    const m = create(9823);
    let resolve;
    m.deps.generateReport = () => new Promise(r => { resolve = r; });
    const task = m.makeReport('synthetic');
    m.setAuthorization({ status: 'revoked', generation: m.meta.generation });
    resolve({ titulo: 'Must not be stored' });
    await task;
    assert.equal(h.lib.store.readJson(m.sid, 'report.json'), null);
});

test('processing actions and retries cannot overwrite refusal with a forged valid payload', async () => {
    const w = await h.startWorker();
    try {
        const uuid = h.uuidFor(9824), platform = { callbackUrl: () => 'http://127.0.0.1:9/api/mida-meet' };
        const body = h.createBody(uuid, platform);
        assert.equal((await w.api('POST', '/api/meetings', body)).status, 201);
        const m = w.worker.byUuid(uuid);
        m.setAuthorization({ status: 'refused', generation: m.meta.generation });
        for (const action of ['say', 'simulate', 'retry_minutes', 'suggestions_on']) assert.equal((await w.api('POST', `/api/meetings/${uuid}/actions`, { action, text: 'private' })).status, 423);
        assert.equal((await w.api('POST', '/api/meetings', { ...body, authorization: { status: 'valid' } })).status, 423);
        assert.equal(m.meta.authorization.status, 'refused');
        assert.equal(w.deps.recall.calls.create.length, 1);
    } finally { await w.worker.close(); }
});

test('a transcript download completing after revocation is discarded', async () => {
    const m = create(9825);
    let resolve;
    m.deps.fetchMedia = () => new Promise(r => { resolve = r; });
    const task = m.finish({ recordings: [{ media_shortcuts: { transcript: { data: { download_url: 'https://synthetic.invalid/transcript' } } } }] });
    await h.waitFor(() => typeof resolve === 'function');
    m.setAuthorization({ status: 'revoked', generation: m.meta.generation });
    resolve(new Response('[]', { status: 200 }));
    await task;
    assert.equal(h.lib.store.readJson(m.sid, 'recall-final.json'), null);
    assert.equal(m.meta.recallTranscript, undefined);
});

test('revocation during a recording stream does not schedule another recovery or finalize media', async () => {
    const m = create(9826);
    let feed;
    m.deps.fetchMedia = async () => new Response(new ReadableStream({ start(controller) { feed = controller; } }));
    const task = m.finish({ recordings: [{ media_shortcuts: { video_mixed: { data: { download_url: 'https://synthetic.invalid/video' } } } }] });
    await h.waitFor(() => fs.existsSync(h.lib.store.file(m.sid, 'recording.mp4.part')));
    const recovery = structuredClone(m.meta.recordingRecovery);
    m.setAuthorization({ status: 'revoked', generation: m.meta.generation });
    feed.enqueue(Buffer.from('must not persist')); feed.close();
    await task;
    assert.deepEqual(m.meta.recordingRecovery, recovery);
    assert.equal(m.meta.recording, undefined);
    assert.equal(fs.existsSync(h.lib.store.file(m.sid, 'recording.mp4')), false);
});
