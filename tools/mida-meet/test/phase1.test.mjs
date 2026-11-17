import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import crypto from 'node:crypto';
import path from 'node:path';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';
import { buildRecordingConfig } from '../lib/recall.js';

const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const w = await h.startWorker(h.fakeDeps({ recall }));
after(async () => { await w.worker.close(); await platform.close(); });

test('manifest ACK is generation-bound and DELETE is blocked until complete', async () => {
    const uuid = h.uuidFor(901), generation = crypto.randomUUID();
    const body = h.createBody(uuid, platform, { generation });
    assert.equal((await w.api('POST', '/api/meetings', body)).status, 201);
    assert.equal(recall.calls.create.at(-1).recording_config, null);
    assert.equal(recall.calls.start.length, 0, 'creation cannot initiate capture');
    for (const endpoint of buildRecordingConfig({ sid: uuid.replaceAll('-', ''), generation }).realtime_endpoints) {
        assert.equal(new URL(endpoint.url).searchParams.get('generation'), generation);
        assert.equal(new URL(endpoint.url).searchParams.has('token'), false, 'workspace signing secret is never sent in a URL');
    }
    const m = w.worker.byUuid(uuid);
    m.meta.status = 'call_ended'; m.meta.endedAt = new Date().toISOString(); m.meta.artifacts = { recording: { status: 'not_produced' }, transcript: { status: 'not_produced' }, minutes: { status: 'not_produced' } }; m.save();
    const manifest = (await w.api('GET', `/api/meetings/${uuid}/manifest`)).json;
    assert.equal(manifest.generation, generation);
    assert.equal((await w.api('DELETE', `/api/meetings/${uuid}`)).status, 409);
    const wrong = await w.api('POST', `/api/meetings/${uuid}/ack`, { generation: crypto.randomUUID(), artifacts: {} });
    assert.equal(wrong.status, 422);
    const artifacts = Object.fromEntries(Object.entries(manifest.artifacts).map(([k]) => [k, { status: 'not_produced' }]));
    assert.equal((await w.api('POST', `/api/meetings/${uuid}/ack`, { generation, artifacts })).status, 200);
    assert.equal((await w.api('DELETE', `/api/meetings/${uuid}`)).status, 204);
    assert.equal((await w.api('POST', '/api/meetings', body)).status, 409, 'a released generation cannot be reused');
});

test('a failed generation cannot create a second bot', async () => {
    const uuid = h.uuidFor(907), body = h.createBody(uuid, platform);
    await w.api('POST', '/api/meetings', body);
    w.worker.byUuid(uuid).onStatus('error');
    const before = recall.calls.create.length;
    assert.equal((await w.api('POST', '/api/meetings', body)).status, 409);
    assert.equal(recall.calls.create.length, before);
});

test('provider participants reach state callbacks once with Unicode and remain isolated and durable', async () => {
    const uuid = h.uuidFor(920), other = h.uuidFor(921);
    await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
    await w.api('POST', '/api/meetings', h.createBody(other, platform));
    const m = w.worker.byUuid(uuid);
    await h.waitFor(() => platform.of(uuid, 'state').length > 0);
    const before = platform.of(uuid, 'state').length;
    const event = { event: 'participant_events.join', data: { data: { participant: { id: 'synthetic-ana', name: 'Participante sintético — São João' }, timestamp: { relative: 1 } } } };
    m.onRecallEvent(event);
    await h.waitFor(() => platform.of(uuid, 'state').length === before + 1);
    assert.deepEqual(platform.of(uuid, 'state').at(-1).participants, ['Participante sintético — São João']);
    assert.deepEqual(w.worker.byUuid(other).state().participants, []);
    assert.equal(h.lib.store.readJson(m.sid, 'meta.json').participants['synthetic-ana'], 'Participante sintético — São João');
    m.onRecallEvent({ ...event, event: 'participant_events.speech_on' });
    await h.sleep(80);
    assert.equal(platform.of(uuid, 'state').length, before + 1, 'unchanged speaker does not flood callbacks');
    m.onRecallEvent({ ...event, data: { data: { ...event.data.data, participant: { id: 'synthetic-ana', name: 'Ana São João' } } } });
    await h.waitFor(() => platform.of(uuid, 'state').length === before + 2);
    assert.deepEqual(platform.of(uuid, 'state').at(-1).participants, ['Ana São João']);
});

test('ambiguous bot creation requires reconciliation against sid and generation metadata', async () => {
    const uuid = h.uuidFor(908), body = h.createBody(uuid, platform);
    const create = recall.createBot;
    recall.createBot = async (payload) => { await create(payload); throw new Error('synthetic lost create response'); };
    try { assert.equal((await w.api('POST', '/api/meetings', body)).status, 503); }
    finally { recall.createBot = create; }
    const m = w.worker.byUuid(uuid), bot = [...recall.bots.values()].at(-1);
    assert.equal(m.meta.creation.status, 'creation_unknown');
    assert.equal((await w.api('POST', '/api/meetings', body)).status, 409);
    const endpoint = `/api/meetings/${uuid}/reconcile`;
    assert.equal((await w.api('POST', endpoint, { generation: crypto.randomUUID(), bot_id: bot.id })).status, 409);
    const metadata = bot.metadata;
    bot.metadata = { ...metadata, sid: 'foreign' };
    assert.equal((await w.api('POST', endpoint, { bot_id: bot.id })).status, 409);
    bot.metadata = { ...metadata, generation: crypto.randomUUID() };
    assert.equal((await w.api('POST', endpoint, { bot_id: bot.id })).status, 409);
    bot.metadata = metadata;
    assert.equal((await w.api('POST', endpoint, { bot_id: bot.id })).status, 200);
    assert.equal(m.meta.botId, bot.id);
    const before = recall.calls.create.length;
    assert.equal((await w.api('POST', '/api/meetings', body)).status, 201);
    assert.equal(recall.calls.create.length, before);
});

test('unsigned Recall callback is rejected when explicit local fallback is disabled', async () => {
    const uuid = h.uuidFor(902);
    const r = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const sid = w.worker.byUuid(uuid).sid;
    const cfg = h.lib.config.config, before = cfg.allowUnsignedRecall;
    cfg.allowUnsignedRecall = false;
    try {
        const response = await fetch(`${w.base}/webhook/recall?sid=${sid}&generation=${w.worker.byUuid(uuid).meta.generation}&token=${h.WEBHOOK_SECRET}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ data: { bot: { id: r.json.bot_id } } }) });
        assert.equal(response.status, 401);
    } finally { cfg.allowUnsignedRecall = before; }
});

test('Recall HMAC signatures require exact body and fresh timestamp', () => {
    const body = Buffer.from('{"data":{"synthetic":true}}');
    const id = 'msg_synthetic_1';
    const ts = String(Math.floor(Date.now() / 1000));
    const key = Buffer.from(h.WEBHOOK_SECRET.slice('whsec_'.length), 'base64');
    const digest = crypto.createHmac('sha256', key).update(`${id}.${ts}.${body}`).digest('base64');
    const headers = { 'webhook-id': id, 'webhook-timestamp': ts, 'webhook-signature': `v1,${digest}` };
    assert.equal(h.lib.app.recallSignatureOk({ headers }, body), true);
    assert.equal(h.lib.app.recallSignatureOk({ headers }, Buffer.from('{}')), false);
    assert.equal(h.lib.app.recallSignatureOk({ headers: { ...headers, 'webhook-signature': 'v1,wrong' } }, body), false);
    const old = String(Math.floor(Date.now() / 1000) - 301);
    const oldDigest = crypto.createHmac('sha256', key).update(`${id}.${old}.${body}`).digest('base64');
    assert.equal(h.lib.app.recallSignatureOk({ headers: { ...headers, 'webhook-timestamp': old, 'webhook-signature': `v1,${oldDigest}` } }, body), false);
    assert.equal(h.lib.app.recallSignatureOk({ headers: h.signedRecallHeaders(body, { timestamp: Number(ts) + 301 }) }, body), false);
    assert.equal(h.lib.app.recallSignatureOk({ headers: { ...headers, 'webhook-signature': `v1,wrong ${headers['webhook-signature']}` } }, body), true);
    assert.equal(h.lib.app.recallSignatureOk({ headers: { ...headers, 'webhook-signature': [headers['webhook-signature']] } }, body), false);
});

const chatEvent = (bot, text) => ({ event: 'participant_events.chat_message', data: { bot: { id: bot }, data: { participant: { id: 1, name: 'Synthetic participant' }, data: { text } } } });
const webhookUrl = (m) => `${w.base}/webhook/recall?sid=${m.sid}&generation=${m.meta.generation}`;
const postSigned = (url, body, headers = h.signedRecallHeaders(body)) => fetch(url, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body });

test('signed HTTP delivery verifies raw bytes, binding and persisted replay identity', async () => {
    const uuid = h.uuidFor(903);
    const created = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const m = w.worker.byUuid(uuid), body = JSON.stringify(chatEvent(created.json.bot_id, 'signed delivery'), null, 2);
    const headers = h.signedRecallHeaders(body);
    assert.equal((await postSigned(webhookUrl(m), body + ' ', headers)).status, 401);
    assert.equal((await postSigned(webhookUrl(m).replace(m.meta.generation, crypto.randomUUID()), body, headers)).status, 400);
    assert.equal((await postSigned(webhookUrl(m), body, headers)).status, 200);
    assert.equal((await postSigned(webhookUrl(m), body, headers)).status, 200);
    const changed = JSON.stringify(chatEvent(created.json.bot_id, 'changed replay'));
    assert.equal((await postSigned(webhookUrl(m), changed, h.signedRecallHeaders(changed, { id: headers['webhook-id'] }))).status, 401);
    assert.equal(h.lib.store.readJsonl(m.sid, 'chat.jsonl').length, 1);
    const cache = path.join(h.dataDirPath, 'recall-deliveries.json');
    const saved = fs.readFileSync(cache);
    try {
        fs.writeFileSync(cache, '{invalid');
        assert.equal((await postSigned(webhookUrl(m), body)).status, 401, 'corrupt replay cache fails closed');
    } finally { fs.writeFileSync(cache, saved); }
});

test('a failed signed HTTP dispatch remains retryable', async () => {
    const uuid = h.uuidFor(904);
    await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const m = w.worker.byUuid(uuid), body = JSON.stringify(chatEvent(m.meta.botId, 'retry after failure'));
    const headers = h.signedRecallHeaders(body), dispatch = m.onRecallEvent;
    m.onRecallEvent = () => { throw new Error('synthetic dispatch failure'); };
    try { assert.equal((await postSigned(webhookUrl(m), body, headers)).status, 500); }
    finally { m.onRecallEvent = dispatch; }
    assert.equal((await postSigned(webhookUrl(m), body, headers)).status, 200);
    assert.equal(h.lib.store.readJsonl(m.sid, 'chat.jsonl').length, 1);
});

async function websocketStatus(url, headers, send = []) {
    return new Promise((resolve, reject) => {
        const socket = new WebSocket(url, { headers });
        socket.on('unexpected-response', (_request, response) => { response.resume(); socket.terminate(); resolve(response.statusCode); });
        socket.on('error', reject);
        socket.on('open', () => { for (const msg of send) socket.send(JSON.stringify(msg)); socket.close(); });
        socket.on('close', () => resolve(101));
    });
}

test('signed websocket upgrades reject replay and foreign bot messages', async () => {
    const a = h.uuidFor(905), b = h.uuidFor(906);
    await w.api('POST', '/api/meetings', h.createBody(a, platform));
    await w.api('POST', '/api/meetings', h.createBody(b, platform));
    const ma = w.worker.byUuid(a), mb = w.worker.byUuid(b);
    const url = `${w.wsBase}/ws/recall?sid=${ma.sid}&generation=${ma.meta.generation}`;
    const cfg = h.lib.config.config, before = cfg.allowUnsignedRecall;
    cfg.allowUnsignedRecall = false;
    try {
        assert.equal(await websocketStatus(url, {}), 401);
        assert.equal(await websocketStatus(url, h.signedRecallHeaders('', { timestamp: Math.floor(Date.now() / 1000) - 301 })), 401);
        assert.equal(await websocketStatus(url.replace(ma.meta.generation, crypto.randomUUID()), h.signedRecallHeaders()), 401);
        const headers = h.signedRecallHeaders();
        assert.equal(await websocketStatus(url, headers, [chatEvent(mb.meta.botId, 'foreign'), chatEvent(null, 'missing'), chatEvent(ma.meta.botId, 'bound')]), 101);
        assert.equal(await websocketStatus(url, headers), 401);
        assert.deepEqual(h.lib.store.readJsonl(ma.sid, 'chat.jsonl').map((x) => x.text), ['bound']);
        assert.equal(h.lib.store.readJsonl(mb.sid, 'chat.jsonl').length, 0);
    } finally { cfg.allowUnsignedRecall = before; }
});

test('corrupt metadata is isolated and corrupt outbox does not reset', async () => {
    const sid = 'deadbeefdeadbeef';
    const d = h.lib.store.dir(sid);
    fs.writeFileSync(h.lib.store.file(sid, 'meta.json'), '{invalid');
    const metas = h.lib.store.loadAllMetas();
    assert.ok(!metas.some((m) => m.sid === sid));
    fs.writeFileSync(h.lib.store.file(sid, 'outbox.json'), '{invalid');
    const ob = new h.lib.outbox.Outbox({ sid, uuid: 'u', url: 'http://127.0.0.1:1', token: 't', cfg: h.lib.config.config.callbacks });
    assert.equal(ob.state.corrupt, true);
    assert.equal(ob.event({ kind: 'synthetic' }), null);
    ob.dispose();
});
