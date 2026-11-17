import { test } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import http from 'node:http';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';
import { CaptureControl, consumeCapturePermit } from '../lib/capture-control.js';
import * as transport from '../lib/recall.js';

const proof = ctx => ({ ...ctx, verified: true, expiresAt: new Date(Date.now() + 60000).toISOString(),
    evidenceHash: 'c'.repeat(64), authorityId: 'fixture', policyVersion: 'fixture', noticeVersion: 'fixture',
    participantIds: ['human-1'], admissionsControlled: true, postProcessingAllowed: true });
const event = (m, type, data) => ({ event: type, data: { bot: { id: m.meta.botId }, data } });

test('real REST adapter uses explicit null entry and one-shot permits, with zero calls for forgeries', async () => {
    const meta = { uuid: crypto.randomUUID(), generation: crypto.randomUUID() };
    meta.sid = meta.uuid.replaceAll('-', '');
    const calls = [], cfg = h.lib.config.config, previousBase = cfg.recall.base;
    const server = http.createServer(async (request, response) => {
        let body = '';
        for await (const chunk of request) body += chunk;
        calls.push({ url: request.url, body: body ? JSON.parse(body) : null });
        response.writeHead(200, { 'content-type': 'application/json' }).end('{"id":"fixture-bot"}');
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    cfg.recall.base = `http://127.0.0.1:${server.address().port}`;
    try {
        const control = new CaptureControl({ meta, save: () => {}, verify: proof,
            provider: { startRecording: (id, body, permit) => transport.startRecording(id, body, permit, meta) },
            recordingConfig: () => transport.buildRecordingConfig(meta) });
        assert.throws(() => transport.createBot({ recording_config: {} }, {}));
        assert.throws(() => transport.startRecording('fixture-bot', {}, {}, meta));
        assert.equal(calls.length, 0);
        const permit = await control.prepareJoin();
        const payload = transport.buildCreateBotPayload({ meetingUrl: 'https://zoom.us/j/123', sid: meta.sid,
            generation: meta.generation, avatarUrl: 'https://fixture.invalid/avatar', gpu: true });
        await transport.createBot(payload, permit);
        assert.equal(calls[0].body.recording_config, null);
        assert.doesNotMatch(calls[0].body.chat.on_bot_join.message, /está a ser gravada/);
        assert.throws(() => transport.createBot(payload, permit));
        meta.botId = 'fixture-bot';
        control.observe('in_call_not_recording');
        await control.start({ generation: meta.generation, request_id: 'only-start' });
        assert.match(calls[1].url, /start_recording\/$/);
        assert.ok(calls[1].body.realtime_endpoints.length > 0);
        assert.equal(control.allowLive(), false);
        control.observe('in_call_recording');
        assert.equal(control.allowLive(), true);
        await control.start({ generation: meta.generation, request_id: 'only-start' });
        assert.equal(calls.length, 2);
    } finally { cfg.recall.base = previousBase; await new Promise(resolve => server.close(resolve)); }
});

test('controlled HTTP input, signed sockets and all Azure/content paths stay shut before verification', async () => {
    const platform = await h.fakePlatform();
    const deps = h.fakeDeps({ verifyCaptureAuthority: ctx => ctx.operation === 'join' ? proof(ctx) : null });
    let media = 0;
    deps.fetchMedia = async () => { media++; return new Response('[]'); };
    const w = await h.startWorker(deps);
    try {
        const uuid = h.uuidFor(12001);
        assert.equal((await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { capture_mode: 'controlled' }))).status, 201);
        const m = w.worker.byUuid(uuid);
        deps.recall.setStatus(m.meta.botId, 'in_call_not_recording');
        await m.poll();
        m.onRecallEvent(event(m, 'audio_mixed_raw.data', { buffer: Buffer.alloc(320).toString('base64') }));
        m.onRecallEvent(event(m, 'transcript.data', { words: [{ text: 'must not persist' }] }));
        await m.handleUtterance('Private', 'Mida, must not send');
        await m.enqueueSpeak('must not synthesize');
        await m.makeReport('must not send');
        await m.finish({ recordings: [{ media_shortcuts: { transcript: { data: { download_url: 'https://fixture.invalid/t' } } } }] });
        const socket = new WebSocket(`${w.wsBase}/ws/recall?sid=${m.sid}&generation=${m.meta.generation}`, { headers: h.signedRecallHeaders() });
        await new Promise((resolve, reject) => {
            socket.once('open', () => { socket.close(); reject(Error('premature stream opened')); });
            socket.once('unexpected-response', (_request, response) => { assert.equal(response.statusCode, 401); response.resume(); resolve(); });
            socket.once('error', resolve);
        });
        for (const action of ['say', 'simulate', 'retry_minutes']) {
            assert.equal((await w.api('POST', `/api/meetings/${uuid}/actions`, { action, text: 'private' })).status, 423);
        }
        assert.equal((await w.api('POST', `/api/meetings/${uuid}/actions`, { action: 'start_capture', request_id: 'forged', authorization: { status: 'valid' } })).status, 423);
        assert.equal(deps.recall.calls.start.length, 0);
        assert.equal(deps.createRecognizer.created.length, 0);
        assert.equal(deps.chat.calls.length, 0);
        assert.equal(media, 0);
        assert.deepEqual(h.lib.store.readJsonl(m.sid, 'live.jsonl'), []);
        assert.deepEqual(h.lib.store.readJsonl(m.sid, 'recall.jsonl'), []);
        await h.waitFor(() => platform.of(uuid, 'state').some(s => s.capture));
        assert.ok(platform.of(uuid, 'state').every(s => !s.participants && !s.authorization));
    } finally { await w.worker.close(); await platform.close(); }
});

test('late admission stops its own provider session and holds private outbox while safe state still delivers', async () => {
    const platform = await h.fakePlatform();
    const deps = h.fakeDeps({ verifyCaptureAuthority: proof });
    const w = await h.startWorker(deps);
    try {
        const ids = [h.uuidFor(12002), h.uuidFor(12003)];
        for (const uuid of ids) {
            await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { capture_mode: 'controlled' }));
            const m = w.worker.byUuid(uuid);
            deps.recall.setStatus(m.meta.botId, 'in_call_not_recording');
            await m.poll();
            assert.equal((await w.api('POST', `/api/meetings/${uuid}/actions`, { action: 'start_capture', request_id: 'start' })).status, 200);
            await m.poll();
        }
        const [a, b] = ids.map(uuid => w.worker.byUuid(uuid));
        assert.equal((await w.api('POST', `/api/meetings/${ids[0]}/actions`, { action: 'stop_capture', generation: b.meta.generation, request_id: 'foreign' })).status, 409);
        // Queue private content without allowing a pump, then revoke through admission.
        a.outbox.stopped = true;
        a.emit({ kind: 'transcript', text: 'held-private-content' });
        a.outbox.stopped = false;
        a.onRecallEvent(event(a, 'participant_events.join', { participant: { id: 'late', name: 'must not persist' } }));
        a.onAudio({ buffer: Buffer.alloc(320).toString('base64') });
        a.sendState();
        await h.waitFor(() => deps.recall.calls.stop.includes(a.meta.botId));
        await h.waitFor(() => platform.of(ids[0], 'state').some(s => s.capture?.state === 'blocked'));
        assert.equal(b.captureControl.allowLive(), true);
        assert.ok(!deps.recall.calls.stop.includes(b.meta.botId));
        assert.equal(deps.createRecognizer.created.length, 0);
        assert.equal(a.participants.size, 0);
        assert.ok(!JSON.stringify(platform.received).includes('held-private-content'));
        assert.ok(a.outbox.state.items.some(item => item.type === 'events'));
    } finally { await w.worker.close(); await platform.close(); }
});

test('expiry and an in-flight start cannot reopen collection after stop', async () => {
    const meta = { uuid: crypto.randomUUID(), generation: crypto.randomUUID(), sid: 'fixture', botId: 'fixture-bot' };
    let release, stopCalls = 0, now = Date.now();
    const provider = { startRecording: () => new Promise(resolve => { release = resolve; }), stopRecording: async () => { stopCalls++; },
        getBot: async () => ({ id: meta.botId, metadata: { app: 'mida-meet', sid: meta.sid, generation: meta.generation }, status_changes: [{ code: 'in_call_not_recording' }] }) };
    const control = new CaptureControl({ meta, save: () => {}, provider, verify: proof, now: () => now });
    const join = await control.prepareJoin();
    now += 120000;
    assert.throws(() => consumeCapturePermit(join, 'join', meta));
    now = Date.now();
    control.observe('in_call_not_recording');
    const starting = control.start({ generation: meta.generation, request_id: 'racing' });
    await h.waitFor(() => typeof release === 'function');
    control.observe('in_call_recording');
    assert.equal(control.allowLive(), false, 'a callback before the HTTP result is insufficient');
    const stopping = control.stop({ generation: meta.generation, request_id: 'stop' });
    assert.equal(control.allowLive(), false);
    release();
    await starting; await stopping;
    control.observe('in_call_recording');
    assert.equal(control.allowLive(), false);
    assert.equal(control.allowProcessing(), false);
    assert.ok(stopCalls > 0);
});

test('an ambiguous unrecorded creation reconciles identity without capture permission or another bot', async () => {
    const platform = await h.fakePlatform(), recall = h.fakeRecall();
    const create = recall.createBot.bind(recall);
    recall.createBot = async payload => {
        const bot = await create(payload);
        recall.bots.delete(bot.id);
        bot.id = 'ambiguous-controlled-bot';
        recall.bots.set(bot.id, bot);
        throw Object.assign(Error('lost response'), { status: 'timeout' });
    };
    const deps = h.fakeDeps({ recall, verifyCaptureAuthority: ctx => ctx.operation === 'join' ? proof(ctx) : null });
    const w = await h.startWorker(deps);
    try {
        const uuid = h.uuidFor(12004), body = h.createBody(uuid, platform, { capture_mode: 'controlled' });
        const result = await w.api('POST', '/api/meetings', body);
        assert.equal(result.status, 503);
        assert.equal(result.json.error_code, 'creation_unknown');
        const m = w.worker.byUuid(uuid), bot = [...recall.bots.values()][0];
        const reconcile = await w.api('POST', `/api/meetings/${uuid}/reconcile`, { bot_id: bot.id });
        assert.equal(reconcile.status, 200);
        assert.equal(m.meta.botId, bot.id);
        assert.equal(m.captureControl.allowLive(), false);
        assert.equal(recall.calls.create.length, 1);
        assert.equal(recall.calls.start.length, 0);
    } finally { await w.worker.close(); await platform.close(); }
});
