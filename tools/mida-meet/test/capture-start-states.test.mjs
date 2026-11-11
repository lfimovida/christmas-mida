import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import * as h from '../test-support/harness.mjs';

// Review #79 MEDIUM 2, worker side (unchanged behaviour, now pinned): the page's «Iniciar captação» maps to
// start_capture, which the worker accepts only from awaiting_authorization, at most one provider start per meeting.
const authority = ({ operation, uuid, generation, botId }) => ({ verified: true, operation, uuid, generation, botId, expiresAt: new Date(Date.now() + 6e4).toISOString(), evidenceHash: 'b'.repeat(64), authorityId: 'fixture-authority', policyVersion: 'fixture-policy', noticeVersion: 'fixture-notice', participantIds: ['human-1'], admissionsControlled: true, postProcessingAllowed: true });
const recall = h.fakeRecall();
const starts = [];
recall.startRecording = async (id) => { starts.push(id); recall.bots.get(id).status_changes.push({ code: 'in_call_recording', created_at: new Date().toISOString() }); };
recall.stopRecording = async (id) => { const bot = recall.bots.get(id); if (bot) bot.status_changes.push({ code: 'in_call_not_recording', created_at: new Date().toISOString() }); };
const platform = await h.fakePlatform();
const w = await h.startWorker(h.fakeDeps({ recall, verifyCaptureAuthority: authority }));
after(async () => { await w.worker.close(); await platform.close(); h.lib.config.config.autoCapture = false; });

let n = 12000;
async function awaiting() {
    const uuid = h.uuidFor(++n);
    assert.equal((await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { capture_mode: 'controlled' }))).status, 201);
    const m = w.worker.byUuid(uuid);
    recall.setStatus(m.meta.botId, 'in_call_not_recording');
    await m.poll();
    return { uuid, m };
}
const start = (uuid, request_id) => w.api('POST', `/api/meetings/${uuid}/actions`, { action: 'start_capture', request_id });

test('automatic start off: a start from awaiting_authorization records once; repeats and other ids start nothing more', async () => {
    h.lib.config.config.autoCapture = false;
    const { uuid, m } = await awaiting();
    assert.equal(m.captureControl.snapshot().state, 'awaiting_authorization', 'no automatic start');
    const before = starts.length;
    assert.equal((await start(uuid, 'click-1')).status, 200);
    await m.poll();
    assert.equal(m.captureControl.snapshot().state, 'capturing');
    assert.equal((await start(uuid, 'click-1')).status, 200, 'same request id is idempotent');
    assert.equal((await start(uuid, 'click-2')).status, 409, 'a second request is a conflict, not a second start');
    assert.equal(starts.length - before, 1);
});

test('automatic start on: a manual start racing the automatic one is refused and only one recording starts', async () => {
    h.lib.config.config.autoCapture = true;
    try {
        const before = starts.length;
        const { uuid, m } = await awaiting();
        const manual = await start(uuid, 'click-race');
        assert.equal(manual.status, 409, JSON.stringify(manual.body));
        await h.waitFor(() => !m.captureControl.startTask && m.captureControl.snapshot().state !== 'awaiting_authorization', { what: 'automatic start' });
        await m.poll();
        assert.equal(m.captureControl.snapshot().state, 'capturing');
        assert.equal(starts.length - before, 1);
    } finally { h.lib.config.config.autoCapture = false; }
});

for (const [state, reach] of [
    ['blocked', async (m) => m.captureControl.block('test_block')],
    ['stopped', async (m, uuid) => assert.equal((await w.api('POST', `/api/meetings/${uuid}/actions`, { action: 'stop_capture', request_id: 'stop-1' })).status, 200)],
]) {
    test(`${state}: start is refused with 423 and starts nothing (the page shows no button here)`, async () => {
        h.lib.config.config.autoCapture = false;
        const { uuid, m } = await awaiting();
        await reach(m, uuid);
        assert.equal(m.captureControl.snapshot().state, state);
        const before = starts.length;
        assert.equal((await start(uuid, `after-${state}`)).status, 423);
        assert.equal(starts.length, before);
    });
}
