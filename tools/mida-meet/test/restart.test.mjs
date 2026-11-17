import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import * as h from '../test-support/harness.mjs';

async function start() {
    const child = spawn(process.execPath, [fileURLToPath(new URL('../test-support/restart-worker.mjs', import.meta.url))], {
        env: { ...process.env, MIDA_TEST_DATA_DIR: h.dataDirPath }, stdio: ['ignore', 'ignore', 'pipe', 'ipc'],
    });
    let errors = '';
    child.stderr.on('data', (chunk) => { errors += chunk; });
    const ready = await Promise.race([
        once(child, 'message').then(([message]) => message),
        once(child, 'exit').then(([code]) => { throw new Error(`Synthetic worker exited ${code}: ${errors}`); }),
    ]);
    const api = async (method, route, body) => {
        const response = await fetch(ready.base + route, { method, headers: { authorization: `Bearer ${h.WORKER_TOKEN}`, 'content-type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
        return { status: response.status, text: await response.text() };
    };
    const stop = async (crash = false) => {
        if (child.exitCode !== null || child.signalCode !== null) return;
        const exited = once(child, 'exit');
        if (crash) child.kill(); else child.send('close');
        await exited;
    };
    const poll = async () => {
        const done = once(child, 'message');
        child.send('poll');
        assert.deepEqual((await done)[0], { polled: true });
    };
    return { ...ready, api, stop, poll };
}

test('process crash preserves signed HTTP replay cache and queued callback generation', async () => {
    let offline = true, worker;
    const platform = await h.fakePlatform({ failWhen: () => offline ? 503 : null });
    const uuid = h.uuidFor(950), body = h.createBody(uuid, platform);
    try {
        worker = await start();
        assert.equal((await worker.api('POST', '/api/meetings', body)).status, 201);
        const meta = h.lib.store.readJson(h.lib.app.sidForUuid(uuid), 'meta.json');
        const event = JSON.stringify({ event: 'participant_events.chat_message', data: { bot: { id: meta.botId }, data: { data: { text: 'durable synthetic chat' } } } });
        const headers = h.signedRecallHeaders(event);
        const deliver = () => fetch(`${worker.base}/webhook/recall?sid=${meta.sid}&generation=${meta.generation}`, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body: event });
        assert.equal((await deliver()).status, 200);
        await h.waitFor(() => platform.attempts.length > 0);
        await worker.stop(true);
        assert.ok(h.lib.store.readJson(meta.sid, 'outbox.json').items.length > 0);
        offline = false;
        worker = await start();
        assert.equal((await deliver()).status, 200);
        assert.equal(h.lib.store.readJsonl(meta.sid, 'chat.jsonl').length, 1, 'replay is suppressed after process restart');
        await h.waitFor(() => platform.events(uuid, 'chat').length === 1);
        assert.ok(platform.of(uuid, 'events').every((payload) => payload.generation === meta.generation));
        assert.equal((await worker.api('POST', '/api/meetings', body)).status, 201);
        assert.equal(h.lib.store.readJson(meta.sid, 'meta.json').botId, meta.botId, 'same bot survives restart');
    } finally { await worker?.stop(); await platform.close(); }
});

test('restart preserves ambiguous creation and isolates corrupt metadata without launching another bot', async () => {
    const platform = await h.fakePlatform();
    const uuid = h.uuidFor(951), generation = h.generationForUuid(uuid), sid = h.lib.app.sidForUuid(uuid);
    h.lib.store.saveMeta({ sid, uuid, generation, status: 'created', creating: true, creation: { status: 'pending' } });
    const corrupt = 'deadbeefdeadbeef';
    const corruptPath = h.lib.store.file(corrupt, 'meta.json');
    fs.writeFileSync(corruptPath, '{invalid');
    let worker;
    try {
        worker = await start();
        assert.equal((await worker.api('POST', '/api/meetings', h.createBody(uuid, platform))).status, 409);
        assert.equal(h.lib.store.readJson(sid, 'meta.json').creation.status, 'creation_unknown');
        assert.equal(fs.readFileSync(corruptPath, 'utf8'), '{invalid');
        const corruptUuid = 'deadbeef-dead-4eef-8ead-beefdeadbeef';
        const corruptSid = h.lib.app.sidForUuid(corruptUuid);
        // The corrupt file uses its own sid; POST must never overwrite it.
        h.lib.store.writeJson(corruptSid, 'meta.json', {});
        await worker.stop(true);
        worker = await start();
        const retry = await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
        assert.equal(retry.status, 409);
        assert.match(retry.text, /creation_unknown/);
        assert.equal(h.lib.store.readJson(sid, 'meta.json').botId, undefined);
        assert.equal((await worker.api('POST', '/api/meetings', h.createBody(corruptUuid, platform))).status, 409);
        assert.deepEqual(h.lib.store.readJson(corruptSid, 'meta.json'), {});
    } finally { await worker?.stop(); await platform.close(); }
});

test('restart resumes finalization and minutes delivery from durable synthetic transcript', async () => {
    const platform = await h.fakePlatform();
    const uuid = h.uuidFor(952), generation = h.generationForUuid(uuid), sid = h.lib.app.sidForUuid(uuid);
    h.lib.store.saveMeta({ sid, uuid, generation, botId: 'synthetic-restart-bot', status: 'done', endedAt: new Date(Date.now() - 700000).toISOString(), creation: { status: 'created' }, callbackUrl: platform.callbackUrl(uuid), callbackToken: 'synthetic', reportStatus: 'a gerar', participants: { 1: 'Synthetic participant' } });
    h.lib.store.append(sid, 'live.jsonl', { rel: 1, speaker: 'Synthetic participant', text: 'Decidido rever a ata sintética.' });
    let worker;
    try {
        worker = await start();
        await worker.poll();
        await h.waitFor(() => platform.of(uuid, 'minutes').length === 1);
        const report = h.lib.store.readJson(sid, 'report.json');
        assert.match(report.resumo, /ata sintética/);
        assert.equal(platform.of(uuid, 'minutes')[0].generation, generation);
        await worker.stop(true);
        worker = await start();
        await worker.poll();
        assert.equal((await worker.api('POST', `/api/meetings/${uuid}/actions`, { generation, action: 'retry_minutes' })).status, 409, 'finalized minutes conflict with a retry and cannot be regenerated');
        const manifest = await worker.api('GET', `/api/meetings/${uuid}/manifest?generation=${generation}`);
        assert.equal(JSON.parse(manifest.text).artifacts.minutes.status, 'ready');
        assert.equal(h.lib.store.readJson(sid, 'report.json').generatedAt, report.generatedAt, 'finalization is not repeated');
        const delivered = platform.received.filter((item) => item.path.endsWith('/minutes') && item.body.uuid === uuid);
        assert.equal(new Set(delivered.map((item) => item.delivery)).size, 1, 'a crash may redeliver the same outbox item, never regenerate it');
    } finally { await worker?.stop(); await platform.close(); }
});
