import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';

const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const media = new Map();
const worker = await h.startWorker(h.fakeDeps({ recall, fetchMedia: async (url) => media.has(url) ? new Response(media.get(url)) : new Response('', { status: 404 }) }));
const cfg = h.lib.config.config;
const old = { ...cfg.recordingRecovery, transcriptWaitMs: cfg.transcriptWaitMs };
after(async () => { Object.assign(cfg.recordingRecovery, old); cfg.transcriptWaitMs = old.transcriptWaitMs; await worker.worker.close(); await platform.close(); });

test('recording remains pending when Recall has no URL, then recovers late', async () => {
    const uuid = h.uuidFor(980), made = await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const m = worker.worker.byUuid(uuid); recall.setStatus(m.meta.botId, 'done'); m.meta.endedAt = new Date(Date.now() - 3600000).toISOString();
    cfg.transcriptWaitMs = 0; cfg.recordingRecovery.retryMs = 0; cfg.recordingRecovery.maxAttempts = 5;
    await worker.worker.pollAll();
    assert.equal(m.meta.recordingRecovery.status, 'pending');
    await worker.worker.pollAll();
    await worker.worker.pollAll();
    assert.equal(m.meta.recordingRecovery.attempts, 3);
    const url = `https://recall.test/${m.meta.botId}/late.mp4`; media.set(url, Buffer.from('synthetic-mp4')); recall.setMedia(m.meta.botId, { videoUrl: url });
    await worker.worker.pollAll();
    assert.equal(m.meta.recordingRecovery.status, 'ready');
    assert.equal(recall.calls.create.filter((call) => call.metadata.sid === m.sid).length, 1);
});

test('temporary media errors recover, definitive errors do not retry or create bots', async () => {
    for (const [index, firstStatus, expected] of [[982, 503, 'temporary_error'], [983, 404, 'not_yet_available'], [984, 403, 'permanent_error']]) {
        const uuid = h.uuidFor(index);
        await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
        const m = worker.worker.byUuid(uuid);
        recall.setStatus(m.meta.botId, 'done');
        m.meta.endedAt = new Date().toISOString(); m.meta.finalReport = true;
        cfg.recordingRecovery.retryMs = 0; cfg.recordingRecovery.maxAttempts = 5;
        const url = `https://recall.test/${m.meta.botId}/recovery.mp4`;
        recall.setMedia(m.meta.botId, { videoUrl: url });
        let downloads = 0;
        m.deps = h.fakeDeps({ recall, fetchMedia: async () => { downloads++; return downloads === 1 ? new Response('', { status: firstStatus }) : new Response('synthetic-mp4'); } });
        await worker.worker.pollAll();
        assert.equal(m.meta.recordingRecovery.lastClassification, expected);
        await worker.worker.pollAll();
        assert.equal(downloads, firstStatus === 403 ? 1 : 2);
        assert.equal(m.meta.recordingRecovery.status, firstStatus === 403 ? 'failed' : 'ready');
        assert.equal(recall.calls.create.filter((call) => call.metadata.sid === m.sid).length, 1);
    }
});

test('restart preserves bounded recording attempts and reuses the original bot', async () => {
    const uuid = h.uuidFor(985);
    await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const original = worker.worker.byUuid(uuid);
    recall.setStatus(original.meta.botId, 'done');
    original.meta.endedAt = new Date().toISOString(); original.meta.finalReport = true;
    cfg.recordingRecovery.retryMs = 0; cfg.recordingRecovery.maxAttempts = 4;
    await worker.worker.pollAll();
    const saved = h.lib.store.readJson(original.sid, 'meta.json');
    original.close();
    const resumed = new h.lib.meeting.Meeting(saved, h.fakeDeps({ recall, fetchMedia: async () => new Response('synthetic-mp4') }));
    try {
        assert.equal(resumed.meta.recordingRecovery.attempts, 1);
        await resumed.finish(await recall.getBot(saved.botId));
        assert.equal(resumed.meta.recordingRecovery.attempts, 2);
        recall.setMedia(saved.botId, { videoUrl: 'https://recall.test/restarted.mp4' });
        await resumed.finish(await recall.getBot(saved.botId));
        assert.equal(resumed.meta.recordingRecovery.status, 'ready');
        assert.equal(resumed.meta.botId, saved.botId);
        assert.equal(recall.calls.create.filter((call) => call.metadata.sid === resumed.sid).length, 1);
    } finally { resumed.close(); }
});

test('recording recovery exhaustion is failed and never not_produced', async () => {
    const uuid = h.uuidFor(981); await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
    const m = worker.worker.byUuid(uuid); recall.setStatus(m.meta.botId, 'done'); m.meta.endedAt = new Date(Date.now() - 3600000).toISOString();
    cfg.transcriptWaitMs = 0; cfg.recordingRecovery.retryMs = 0; cfg.recordingRecovery.maxAttempts = 1;
    await worker.worker.pollAll(); await worker.worker.pollAll();
    assert.equal(m.meta.recordingRecovery.status, 'failed');
    assert.equal(m.artifactInfo('recording').status, 'failed');
    assert.notEqual(m.artifactInfo('recording').status, 'not_produced');
});
