// Round-2 hardening: secrets on the Recall entry points, idempotent creates (202 while Recall is still
// creating, token rotation), new session after a failure, retention (DELETE + TTL sweep), URL rules,
// capacity, deleted bots, file modes, avatar token after the end, usage after the minutes, KB reload.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';

const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const media = new Map();
const deps = h.fakeDeps({ recall, fetchMedia: async (url) => (media.has(url) ? new Response(media.get(url)) : new Response('', { status: 404 })) });
const w = await h.startWorker(deps);
const cfg = h.lib.config.config;
after(async () => { await w.worker.close(); await platform.close(); });

const meetingDir = (u) => path.join(h.dataDirPath, 'meetings', h.lib.app.sidForUuid(u));
const create = (u, extra) => w.api('POST', '/api/meetings', h.createBody(u, platform, extra));
const wsStatus = (url) => new Promise((resolve) => {
    const ws = new WebSocket(url);
    ws.on('open', () => { ws.close(); resolve(101); });
    ws.on('unexpected-response', (_req, res) => resolve(res.statusCode));
    ws.on('error', () => resolve('error'));
});

test('Recall webhook and websocket refuse a missing or wrong secret (401) and write nothing', async () => {
    const u = h.uuidFor(301);
    const r = await create(u);
    const sid = h.lib.app.sidForUuid(u);
    const chat = { event: 'participant_events.chat_message', data: { bot: { id: r.json.bot_id }, data: { participant: { id: 1, name: 'Intruso' }, data: { text: 'injetado' } } } };
    for (const q of [`?sid=${sid}`, `?sid=${sid}&token=wrong`, `?sid=${sid}&token=`]) {
        const res = await fetch(`${w.base}/webhook/recall${q}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(chat) });
        assert.equal(res.status, 401, q);
        assert.equal(await wsStatus(`${w.wsBase}/ws/recall${q}`), 401, 'ws ' + q);
    }
    await w.worker.byUuid(u).outbox.drained();
    assert.ok(!fs.existsSync(path.join(meetingDir(u), 'chat.jsonl')), 'nothing written');
    assert.equal(platform.events(u, 'chat').length, 0);
    // The right secret works (so the negative checks above are not vacuous).
    const generation = w.worker.byUuid(u).meta.generation;
    const ok = await fetch(`${w.base}/webhook/recall?sid=${sid}&generation=${generation}&token=${h.WEBHOOK_SECRET}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(chat) });
    assert.equal(ok.status, 200);
    assert.equal(await wsStatus(`${w.wsBase}/ws/recall?sid=${sid}&generation=${generation}&token=${h.WEBHOOK_SECRET}`), 101);
    await h.waitFor(() => fs.existsSync(path.join(meetingDir(u), 'chat.jsonl')), { what: 'chat written' });
});

test('re-POST while Recall is still creating → 202 joining; afterwards 201 with the bot', async () => {
    let release;
    const gated = h.fakeRecall({ gate: new Promise((r) => { release = r; }) });
    const original = deps.recall;
    deps.recall = gated;
    const u = h.uuidFor(302);
    try {
        const first = create(u);
        await h.waitFor(() => gated.calls.create.length === 1, { what: 'create in flight' });
        const again = await create(u);
        assert.equal(again.status, 202);
        assert.deepEqual({ status: again.json.status, bot_id: again.json.bot_id }, { status: 'joining', bot_id: null });
        release();
        const r = await first;
        assert.equal(r.status, 201);
        const later = await create(u);
        assert.equal(later.status, 201);
        assert.equal(later.json.bot_id, r.json.bot_id);
        assert.equal(gated.calls.create.length, 1, 'never a second bot');
    } finally {
        deps.recall = original;
    }
});

test('an idempotent re-POST refreshes the callback token: the next callback uses the new one', async () => {
    const u = h.uuidFor(303);
    await create(u);
    const m = w.worker.byUuid(u);
    await m.outbox.drained();
    const r = await create(u, { callback_token: 'rotated-token' });
    assert.equal(r.status, 201);
    await w.api('POST', `/api/meetings/${u}/actions`, { action: 'mute' });
    await m.outbox.drained();
    const last = platform.received.filter((x) => x.body.uuid === u).at(-1);
    assert.equal(last.auth, 'Bearer rotated-token');
    assert.equal(JSON.parse(fs.readFileSync(path.join(meetingDir(u), 'meta.json'), 'utf8')).callbackToken, 'rotated-token');
});

test('re-create after a mid-call fatal starts a clean session: old artifacts and minutes archived', async () => {
    const u = h.uuidFor(304);
    const r1 = await create(u);
    recall.setStatus(r1.json.bot_id, 'in_call_recording');
    await w.worker.pollAll();
    await w.api('POST', `/api/meetings/${u}/actions`, { action: 'simulate', text: 'Frase da sessão antiga.', speaker: 'Ana' });
    recall.setStatus(r1.json.bot_id, 'fatal');
    await w.worker.pollAll();
    await w.worker.byUuid(u).outbox.drained();
    assert.match(platform.of(u, 'minutes')[0].minutes_text, /antiga/);
    assert.equal((await w.api('GET', `/api/meetings/${u}/artifacts/transcript`)).status, 200);

    assert.equal((await create(u)).status, 409, 'the failed generation cannot launch a second bot');
    const generation = crypto.randomUUID();
    assert.equal((await create(u, { generation })).status, 409, 'old artifacts need an ACK before replacement');
    const old = w.worker.byUuid(u);
    // Synthetic provider proof: this fatal bot produced no recording.
    old.meta.artifacts = { recording: { status: 'not_produced' } }; old.save();
    assert.equal((await w.api('POST', `/api/meetings/${u}/ack`, { artifacts: old.manifest().artifacts })).status, 200);
    const r2 = await create(u, { generation });
    assert.equal(r2.status, 201);
    assert.notEqual(r2.json.bot_id, r1.json.bot_id);
    for (const kind of ['transcript', 'minutes', 'recording']) assert.equal((await w.api('GET', `/api/meetings/${u}/artifacts/${kind}`)).status, 404, kind);
    assert.ok(fs.existsSync(path.join(meetingDir(u), 'sessions', '1', 'live.jsonl')), 'old session archived');
    assert.equal((await create(u, { generation: old.meta.generation })).status, 409, 'archived generations cannot be reused');

    await w.api('POST', `/api/meetings/${u}/actions`, { action: 'simulate', text: 'Frase da sessão nova.', speaker: 'Rui' });
    recall.setStatus(r2.json.bot_id, 'done');
    w.worker.byUuid(u).meta.endedAt = new Date(Date.now() - 3600_000).toISOString();
    await w.worker.pollAll();
    await w.worker.byUuid(u).outbox.drained();
    const second = platform.of(u, 'minutes')[1];
    assert.match(second.minutes_text, /nova/);
    assert.doesNotMatch(second.minutes_text, /antiga/);
    assert.doesNotMatch((await w.api('GET', `/api/meetings/${u}/artifacts/transcript`)).text, /antiga/);
});

test('after the minutes, a last state callback carries the full usage (minutes tokens included)', async () => {
    const u = h.uuidFor(305);
    const r = await create(u);
    await w.api('POST', `/api/meetings/${u}/actions`, { action: 'simulate', text: 'Ficou decidido rever.', speaker: 'Ana' });
    recall.setStatus(r.json.bot_id, 'done');
    const m = w.worker.byUuid(u);
    m.meta.endedAt = new Date(Date.now() - 3600_000).toISOString();
    await w.worker.pollAll();
    await m.outbox.drained();
    const states = platform.of(u, 'state');
    const [minutes] = platform.of(u, 'minutes');
    const endState = states.find((s) => s.status === 'ended');
    const last = states.at(-1);
    assert.ok(last.usage.llm_tokens > endState.usage.llm_tokens, 'tokens of the minutes reported after the end');
    assert.equal(minutes.usage.llm_tokens, last.usage.llm_tokens);
    const order = platform.received.filter((x) => x.body.uuid === u).map((x) => x.path.split('/').at(-1));
    assert.ok(order.lastIndexOf('state') > order.indexOf('minutes'));
});

test('the recording is retried after the recovery delay and minutes, then polling stops', async () => {
    const u = h.uuidFor(306);
    const r = await create(u);
    const m = w.worker.byUuid(u);
    await m.handleUtterance('Ana', 'Uma frase.');
    recall.setStatus(r.json.bot_id, 'done');
    m.meta.endedAt = new Date(Date.now() - 3600_000).toISOString();
    await w.worker.pollAll();
    assert.equal(m.meta.finalReport, true);
    assert.equal(m.meta.recording, undefined);
    const vUrl = `https://recall.test/${r.json.bot_id}/late.mp4`;
    media.set(vUrl, 'late-mp4');
    recall.setMedia(r.json.bot_id, { videoUrl: vUrl });
    m.meta.recordingRecovery.nextAttemptAt = new Date(0).toISOString();
    await w.worker.pollAll();
    assert.equal(m.meta.recording, 'recording.mp4');
    let calls = 0;
    const getBot = recall.getBot;
    recall.getBot = async (id) => { if (id === r.json.bot_id) calls++; return getBot(id); };
    await w.worker.pollAll();
    recall.getBot = getBot;
    assert.equal(calls, 0, 'no more polling once minutes and recording are in');
});

test('a bot Recall no longer knows → failed, and polling stops', async () => {
    const u = h.uuidFor(307);
    const r = await create(u);
    recall.forget(r.json.bot_id);
    await w.worker.pollAll();
    const m = w.worker.byUuid(u);
    assert.equal(m.state().status, 'failed');
    await m.outbox.drained();
    assert.equal(platform.of(u, 'state').at(-1).status, 'failed');
    let calls = 0;
    const getBot = recall.getBot;
    recall.getBot = async (id) => { if (id === r.json.bot_id) calls++; return getBot(id); };
    await w.worker.pollAll();
    recall.getBot = getBot;
    assert.equal(calls, 0);
});

test('DELETE removes an ended meeting\'s files; live meetings refuse; TTL sweep only takes old ended|failed', async () => {
    const live = h.uuidFor(308), ended = h.uuidFor(309), oldEnded = h.uuidFor(310), recent = h.uuidFor(311);
    const rl = await create(live);
    recall.setStatus(rl.json.bot_id, 'in_call_recording');
    for (const u of [ended, oldEnded, recent]) {
        const r = await create(u);
        recall.setStatus(r.json.bot_id, 'done');
        await w.worker.byUuid(u).handleUtterance('Teste', 'Linha sintética da reunião.');
        const recordingUrl = `https://recall.test/${r.json.bot_id}/recording.mp4`;
        media.set(recordingUrl, Buffer.from('....ftypisomsynthetic-recording'));
        recall.setMedia(r.json.bot_id, { videoUrl: recordingUrl });
    }
    const oldTranscriptWait = cfg.transcriptWaitMs;
    cfg.transcriptWaitMs = 0;
    try { await w.worker.pollAll(); } finally { cfg.transcriptWaitMs = oldTranscriptWait; }

    // Destructive cleanup requires a durable platform ACK for the complete
    // manifest, including artifacts that were not produced.
    const manifestResponse = await w.api('GET', `/api/meetings/${ended}/manifest`);
    assert.equal(manifestResponse.status, 200, `manifest response: ${manifestResponse.status} ${manifestResponse.text}`);
    const manifest = manifestResponse.json;
    const acknowledged = Object.fromEntries(Object.entries(manifest.artifacts)
        .map(([kind, artifact]) => [kind, { status: artifact.status, size: artifact.size, sha256: artifact.sha256 }]));
    const ackResult = await w.api('POST', `/api/meetings/${ended}/ack`, {
        generation: manifest.generation, artifacts: acknowledged,
    });
    assert.equal(ackResult.status, 200, ackResult.text);

    assert.equal((await w.api('DELETE', `/api/meetings/${live}`)).status, 409);
    assert.equal((await w.api('DELETE', `/api/meetings/${ended}`, undefined, null)).status, 401);
    assert.ok(fs.existsSync(meetingDir(ended)));
    assert.equal((await w.api('DELETE', `/api/meetings/${ended}`)).status, 204);
    assert.ok(!fs.existsSync(meetingDir(ended)), 'files removed');
    assert.equal((await w.api('GET', `/api/meetings/${ended}`)).status, 404);
    await h.sleep(100); // late callbacks / writes must not recreate the folder
    assert.ok(!fs.existsSync(meetingDir(ended)));

    w.worker.byUuid(oldEnded).meta.endedAt = new Date(Date.now() - (cfg.retentionDays + 1) * 86400000).toISOString();
    w.worker.byUuid(live).meta.createdAt = new Date(Date.now() - 400 * 86400000).toISOString();
    assert.equal(w.worker.sweep(), 0, 'TTL cannot bypass the artifact ACK');
    assert.ok(fs.existsSync(meetingDir(oldEnded)), 'unacknowledged artifacts preserved');
    const oldManifest = (await w.api('GET', `/api/meetings/${oldEnded}/manifest`)).json;
    assert.equal((await w.api('POST', `/api/meetings/${oldEnded}/ack`, {
        generation: oldManifest.generation, artifacts: oldManifest.artifacts,
    })).status, 200);
    assert.equal(w.worker.sweep(), 1);
    assert.ok(!fs.existsSync(meetingDir(oldEnded)));
    assert.ok(fs.existsSync(meetingDir(recent)) && fs.existsSync(meetingDir(live)));
    assert.equal(cfg.retentionDays, 30);
});

test('URLs: https only (http just for localhost with the dev flag), never link-local or metadata hosts', async () => {
    const u = h.uuidFor(312);
    const bad = [
        { join_url: 'http://zoom.us/j/1' },
        { join_url: 'https://169.254.169.254/latest' },
        { callback_url: 'http://10.0.0.5/cb' },
        { callback_url: 'https://169.254.169.254/cb' },
        { callback_url: 'https://metadata.google.internal/cb' },
        { callback_url: 'https://user:pass@platform.test/cb' },
        { callback_url: 'javascript:alert(1)' },
    ];
    for (const extra of bad) assert.equal((await create(u, extra)).status, 422, JSON.stringify(extra));
    cfg.allowHttp = false;
    try {
        assert.equal((await create(u)).status, 422, 'http://127.0.0.1 refused without MIDA_MEET_ALLOW_HTTP');
    } finally {
        cfg.allowHttp = true;
    }
    const origins = cfg.callbackOrigins;
    cfg.callbackOrigins = ['https://platform.test'];
    try {
        assert.equal((await create(u, { callback_url: 'https://platform.test/api/mida-meet/meetings/x' })).status, 201);
    } finally { cfg.callbackOrigins = origins; }
});

test('capacity: one create over MIDA_MEET_MAX_MEETINGS active meetings → 503', async () => {
    const before = cfg.maxMeetings;
    const active = Number((await (await fetch(w.base + '/healthz')).json()).meetings.live) + Number((await (await fetch(w.base + '/healthz')).json()).meetings.joining);
    cfg.maxMeetings = active + 1;
    try {
        assert.equal((await create(h.uuidFor(313))).status, 201);
        const r = await create(h.uuidFor(314));
        assert.equal(r.status, 503);
        assert.equal(w.worker.byUuid(h.uuidFor(314)), undefined);
        assert.equal((await create(h.uuidFor(313))).status, 201, 'an idempotent retry is not a new meeting');
    } finally {
        cfg.maxMeetings = before;
    }
});

test('meeting files are owner-only (dirs 0700, meta.json/outbox.json 0600)', async () => {
    const u = h.uuidFor(315);
    await create(u);
    await w.worker.byUuid(u).outbox.drained();
    const mode = (p) => fs.statSync(p).mode & 0o777;
    if (process.platform !== 'win32') {
        assert.equal(mode(meetingDir(u)), 0o700);
        assert.equal(mode(path.join(meetingDir(u), 'meta.json')), 0o600);
        assert.equal(mode(path.join(meetingDir(u), 'outbox.json')), 0o600);
    }
});

test('the avatar token stops working when the meeting ends: socket closed, page and reconnect refused', async () => {
    const u = h.uuidFor(316);
    const r = await create(u);
    const av = await h.connectAvatar(w.wsBase, r.json.avatar_url);
    const closed = new Promise((res) => av.ws.on('close', res));
    const a = new URL(r.json.avatar_url);
    const wsUrl = `${w.wsBase}/ws/avatar?s=${a.searchParams.get('s')}&t=${a.searchParams.get('t')}`;
    recall.setStatus(r.json.bot_id, 'call_ended');
    await w.worker.pollAll();
    await closed;
    assert.equal((await fetch(`${w.base}/avatar${a.search}`)).status, 403);
    assert.equal(await wsStatus(wsUrl), 401);
});

test('knowledge base: /healthz shows authorized chunks; authenticated reload preserves valid cached content', async () => {
    const { documentDigest, publishSnapshot } = await import('../lib/snapshot.js');
    let hz = await (await fetch(w.base + '/healthz')).json();
    assert.equal(hz.kb_chunks, 0);
    assert.equal(hz.kb_empty, true);
    const chunks = [
        { src: 'synthetic', h: 'Artigo 1', c: 'texto sintético', e: [0.1, 0.2, 0.3] },
        { src: 'synthetic', h: 'Artigo 2', c: 'mais texto sintético', e: [0.3, 0.2, 0.1] },
    ];
    const doc = { id: 'synthetic', source: 'fixture://synthetic', sha256: documentDigest(chunks), chunks };
    fs.writeFileSync(path.join(h.dataDirPath, 'AUTH.json'), JSON.stringify({
        schema: 'mida-kb-authorization', version: '1.0',
        documents: [{ ...doc, chunks: 2, embedding_dimensions: 3, kind: 'manual' }],
    }));
    const input = path.join(h.dataDirPath, 'synthetic-input.json');
    fs.writeFileSync(input, JSON.stringify({ schema: 'mida-kb', version: '1.0', documents: [doc] }));
    const published = publishSnapshot({ input, root: h.dataDirPath });
    assert.equal((await w.api('POST', '/api/kb/reload', {}, null)).status, 401);
    const r = await w.api('POST', '/api/kb/reload', {});
    assert.equal(r.status, 200);
    assert.equal(r.json.kb_chunks, 2);
    hz = await (await fetch(w.base + '/healthz')).json();
    assert.equal(hz.kb_chunks, 2);
    fs.writeFileSync(published.path, '{broken');
    assert.equal((await w.api('POST', '/api/kb/reload', {})).status, 500);
    assert.equal((await (await fetch(w.base + '/healthz')).json()).kb_chunks, 2, 'a broken file keeps the previous base');
});

const fakeWs = () => ({ readyState: 1, sent: [], send(x) { this.sent.push(x); }, close() { this.readyState = 3; } });
const bareMeeting = (n) => new h.lib.meeting.Meeting({ sid: `lifecyclebare${n}`, generation: h.generationForUuid(h.uuidFor(n)), status: 'in_call_recording', gpu: true, proactive: true }, h.fakeDeps());

test('avatar diagnostics do not expose supplied text or allow forged log lines', () => {
    const m = bareMeeting(1);
    const lines = [];
    const orig = console.log;
    console.log = (...a) => lines.push(a.join(' '));
    try {
        m.onAvatarMessage({ type: 'log', text: 'ok\n[2026-10-09T00:00:00Z] [other] forged\r\nmore\u2028x' });
    } finally {
        console.log = orig;
    }
    const line = lines.find((l) => l.includes('avatar diagnostic received'));
    assert.ok(line);
    assert.doesNotMatch(line, /[\r\n\u2028\u2029]/);
    assert.doesNotMatch(lines.join('\n'), /forged|other|more/);
    m.close();
});

test('close() cancels a pending greeting (no speech after the meeting is closed)', async () => {
    const m = bareMeeting(2);
    let spoke = 0;
    m.enqueueSpeak = () => { spoke++; };
    m.addAvatar(fakeWs());
    m.recordingLive = true;
    m.maybeGreet();
    assert.ok(m.greetTimer, 'greeting scheduled');
    m.close();
    assert.equal(m.greetTimer, null);
    await h.sleep(2800);
    assert.equal(spoke, 0);
    // Control: without close() the same timer does speak.
    const c = bareMeeting(3);
    c.enqueueSpeak = () => { spoke++; };
    c.addAvatar(fakeWs());
    c.recordingLive = true;
    c.maybeGreet();
    await h.sleep(2800);
    assert.equal(spoke, 1);
    c.close();
});

