// LF-1845: Recall's copy of a meeting is deleted once the platform ACKs its own copy; failures are
// logged and retried with backoff, never block the ACK, and the queue survives a restart.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import * as h from '../test-support/harness.mjs';
import { createRecallPurge, PURGE_FILE } from '../lib/recall-purge.js';

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'recall-purge-'));

test('queue: success removes the entry; a failure backs off; 404 counts as done; it gives up after maxAttempts', async () => {
    const dir = tmp();
    let clock = 1_000_000;
    const answers = new Map([['ok', [null]], ['flaky', [500, null]], ['gone', [404]], ['dead', [500, 500, 500]]]);
    const calls = [];
    const purge = createRecallPurge({
        dir, now: () => clock, maxAttempts: 3, baseMs: 1000, maxMs: 5000,
        deleteMedia: async (id) => {
            calls.push(id);
            const status = answers.get(id).shift();
            if (status) throw Object.assign(new Error('fake'), { status });
        },
    });
    for (const id of answers.keys()) assert.equal(purge.enqueue(id, 'sid'), true);
    assert.equal(purge.enqueue('ok', 'sid'), false, 'a bot is queued once');

    await purge.runOnce();
    assert.deepEqual(Object.keys(purge.pending()).sort(), ['dead', 'flaky']);
    assert.equal(purge.pending().flaky.attempts, 1);
    assert.equal(purge.pending().flaky.nextAt, clock + 1000, 'first retry after baseMs');

    await purge.runOnce();
    assert.equal(calls.filter((c) => c === 'flaky').length, 1, 'not retried before nextAt');

    clock += 1000;
    await purge.runOnce();
    assert.deepEqual(Object.keys(purge.pending()), ['dead']);
    assert.equal(purge.pending().dead.nextAt, clock + 2000, 'backoff doubles');

    clock += 2000;
    await purge.runOnce();
    assert.deepEqual(purge.pending(), {}, 'gave up after maxAttempts (logged), queue empty');
    const f = purge.failed().dead;
    assert.deepEqual({ sid: f.sid, status: f.status, attempts: f.attempts }, { sid: 'sid', status: 500, attempts: 3 }, 'the give-up is kept in failed');
    assert.ok(f.firstAt < f.lastAt);
    assert.equal(purge.done().ok.sid, 'sid', 'done keeps the sid');

    // Survives a restart: a new instance on the same dir sees what is still queued.
    purge.enqueue('later', 'sid');
    const again = createRecallPurge({ dir, deleteMedia: async () => {} });
    assert.ok(again.pending().later);
    assert.ok(fs.existsSync(path.join(dir, PURGE_FILE)));
    fs.rmSync(dir, { recursive: true, force: true });
});

test('queue: an enqueue made while a pass waits on Recall is not lost (#1466 review)', async () => {
    const dir = tmp();
    let release;
    const gate = new Promise((r) => { release = r; });
    const calls = [];
    const purge = createRecallPurge({ dir, deleteMedia: async (id) => { calls.push(id); if (id === 'A') await gate; } });
    purge.enqueue('A', 'sa');
    const pass = purge.runOnce();
    await new Promise((r) => setImmediate(r));
    assert.deepEqual(calls, ['A'], 'the pass is waiting on A');
    assert.equal(purge.enqueue('B', 'sb'), true, 'B queued during the pass');
    release();
    await pass;
    assert.ok(purge.pending().B, 'B survives the pass that started before it');
    await purge.runOnce();
    assert.deepEqual(calls, ['A', 'B']);
    assert.deepEqual(purge.pending(), {});
    fs.rmSync(dir, { recursive: true, force: true });
});

test('queue: a bot already purged is never asked again', async () => {
    const dir = tmp();
    const calls = [];
    const purge = createRecallPurge({ dir, deleteMedia: async (id) => { calls.push(id); } });
    purge.enqueue('x', 's');
    await purge.runOnce();
    assert.deepEqual(purge.pending(), {});
    assert.ok(purge.done().x);
    assert.equal(purge.enqueue('x', 's'), false, 'the catch-up after an ACK purge does not re-queue');
    await purge.runOnce();
    assert.deepEqual(calls, ['x'], 'Recall asked once per bot');
    fs.rmSync(dir, { recursive: true, force: true });
});

test('queue: 409 (maybe still in a call) stays queued and is retried until a 2xx (#1466 review)', async () => {
    const dir = tmp();
    let clock = 1_000_000;
    const answers = [409, 409, null];
    const purge = createRecallPurge({ dir, now: () => clock, baseMs: 1000, deleteMedia: async () => { const s = answers.shift(); if (s) throw Object.assign(new Error('fake'), { status: s }); } });
    purge.enqueue('busy', 's');
    await purge.runOnce();
    assert.equal(purge.pending().busy.attempts, 1, '409 is not done');
    assert.ok(!purge.done().busy);
    clock += 1000; await purge.runOnce();
    clock += 2000; await purge.runOnce();
    assert.deepEqual(purge.pending(), {});
    assert.equal(purge.done().busy.sid, 's');
    assert.deepEqual(answers, []);
    fs.rmSync(dir, { recursive: true, force: true });
});

test('queue: 401 is permanent: failed after permanentAttempts with its status; a later success clears it', async () => {
    const dir = tmp();
    let clock = 1_000_000, status = 401;
    const purge = createRecallPurge({ dir, now: () => clock, baseMs: 1000, deleteMedia: async () => { if (status) throw Object.assign(new Error('fake'), { status }); } });
    purge.enqueue('b', 's1');
    for (let i = 0; i < 3; i++) { await purge.runOnce(); clock += 10_000; }
    assert.deepEqual(purge.pending(), {});
    assert.deepEqual({ ...purge.failed().b, firstAt: undefined, lastAt: undefined }, { sid: 's1', status: 401, attempts: 3, firstAt: undefined, lastAt: undefined });
    // A later catch-up enqueue (worker DELETE) may retry it; success removes the failed trace.
    status = null;
    assert.equal(purge.enqueue('b', 's1'), true);
    await purge.runOnce();
    assert.deepEqual(purge.failed(), {});
    assert.ok(purge.done().b);
    fs.rmSync(dir, { recursive: true, force: true });
});

test('store: a corrupt recall-purge.json is kept aside, not wiped by the next save', async () => {
    const dir = tmp();
    fs.writeFileSync(path.join(dir, PURGE_FILE), '{"queue": {"x": tru');
    const purge = createRecallPurge({ dir, deleteMedia: async () => {} });
    assert.equal(purge.enqueue('y', 's'), true);
    const kept = fs.readdirSync(dir).filter((n) => n.startsWith(`${PURGE_FILE}.corrupt-`));
    assert.equal(kept.length, 1);
    assert.equal(fs.readFileSync(path.join(dir, kept[0]), 'utf8'), '{"queue": {"x": tru');
    assert.ok(purge.pending().y);
    fs.rmSync(dir, { recursive: true, force: true });
});

const platform = await h.fakePlatform();
const recall = h.fakeRecall({ deleteMediaStatus: (id) => (id === failingBot ? 503 : null) });
let failingBot = null;
const w = await h.startWorker(h.fakeDeps({ recall }));
const cfg = h.lib.config.config;
after(async () => { cfg.recallDeleteMedia = false; await w.worker.close(); await platform.close(); });

async function endedAndAcked(n, { ack = true } = {}) {
    const uuid = h.uuidFor(n), generation = crypto.randomUUID();
    assert.equal((await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { generation }))).status, 201);
    const m = w.worker.byUuid(uuid);
    m.meta.status = 'call_ended'; m.meta.endedAt = new Date().toISOString();
    m.meta.artifacts = { recording: { status: 'not_produced' }, transcript: { status: 'not_produced' }, minutes: { status: 'not_produced' } };
    m.save();
    const artifacts = { recording: { status: 'not_produced' }, transcript: { status: 'not_produced' }, minutes: { status: 'not_produced' } };
    const r = ack ? await w.api('POST', `/api/meetings/${uuid}/ack`, { generation, artifacts }) : null;
    return { uuid, m, r };
}

test('flag off (default): the ACK and the DELETE never touch Recall media', async () => {
    cfg.recallDeleteMedia = false;
    const { uuid, r } = await endedAndAcked(1845);
    assert.equal(r.status, 200);
    assert.equal((await w.api('DELETE', `/api/meetings/${uuid}`)).status, 204);
    await w.worker.recallPurge.runOnce();
    assert.deepEqual(recall.calls.deleteMedia, []);
});

test('flag on: the ACK deletes that bot\'s media at Recall; a live meeting is never purged', async () => {
    cfg.recallDeleteMedia = true;
    const { m, r } = await endedAndAcked(1846);
    assert.equal(r.status, 200);
    await w.worker.recallPurge.runOnce();
    assert.deepEqual(recall.calls.deleteMedia, [m.meta.botId]);
    // The worker-copy DELETE afterwards (its catch-up enqueue) does not ask Recall a second time.
    assert.equal((await w.api('DELETE', `/api/meetings/${m.meta.uuid}`)).status, 204);
    await w.worker.recallPurge.runOnce();
    assert.deepEqual(recall.calls.deleteMedia, [m.meta.botId]);

    // Not ACKed / still live: nothing is queued.
    const live = await endedAndAcked(1847, { ack: false });
    live.m.meta.status = 'in_call_recording'; live.m.save();
    await w.worker.recallPurge.runOnce();
    assert.ok(!recall.calls.deleteMedia.includes(live.m.meta.botId));
});

test('flag on: Recall failing never blocks the ACK or the DELETE; the bot stays queued for a retry', async () => {
    cfg.recallDeleteMedia = true;
    const { uuid, m, r } = await (async () => {
        const out = await endedAndAcked(1848, { ack: false });
        failingBot = out.m.meta.botId;
        const artifacts = { recording: { status: 'not_produced' }, transcript: { status: 'not_produced' }, minutes: { status: 'not_produced' } };
        const ack = await w.api('POST', `/api/meetings/${out.uuid}/ack`, { generation: out.m.meta.generation, artifacts });
        return { ...out, r: ack };
    })();
    assert.equal(r.status, 200, 'the ACK answers even though Recall is down');
    await w.worker.recallPurge.runOnce();
    assert.ok(recall.calls.deleteMedia.includes(m.meta.botId));
    assert.equal(w.worker.recallPurge.pending()[m.meta.botId].attempts, 1);
    assert.equal((await w.api('DELETE', `/api/meetings/${uuid}`)).status, 204, 'the worker copy can still be released');
    assert.ok(w.worker.recallPurge.pending()[m.meta.botId], 'still queued after the meeting is gone');
    const hz = await (await fetch(w.base + '/healthz')).json();
    assert.deepEqual(hz.recall_purge, { queued: 1, failed: 0 }, '/healthz counts the purge queue (no ids)');
});
