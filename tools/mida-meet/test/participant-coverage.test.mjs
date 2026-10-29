import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { CaptureControl } from '../lib/capture-control.js';

async function active(extra = {}) {
    const meta = { uuid: crypto.randomUUID(), generation: crypto.randomUUID(), sid: 'fixture', botId: 'bot-fixture', platform: 'zoom' };
    const calls = { start: 0, stop: 0, leave: 0 };
    let clock = Date.now();
    const c = new CaptureControl({ meta, save() {}, now: () => clock, recordingConfig: () => ({}),
        verify: ctx => ({ ...ctx, verified: true, expiresAt: new Date(clock + 60000).toISOString(),
            evidenceHash: 'e'.repeat(64), authorityId: 'approved-fixture-only', policyVersion: 'fixture', noticeVersion: 'fixture',
            participantIds: ['initial', 'late-covered'], admissionsControlled: true, postProcessingAllowed: true, ...extra }),
        provider: { startRecording: async () => { calls.start++; }, stopRecording: async () => { calls.stop++; },
            leaveCall: async () => { calls.leave++; }, getBot: async () => ({ id: meta.botId,
                metadata: { app: 'mida-meet', sid: meta.sid, generation: meta.generation }, status_changes: [{ code: 'in_call_recording' }] }) } });
    await c.prepareJoin(); c.observe('in_call_not_recording');
    await c.start({ generation: meta.generation, request_id: 'start' }); c.observe('in_call_recording');
    return { c, meta, calls, expire: () => { clock += 60001; } };
}

test('late participant already covered by verified proof and duplicate callbacks do not interrupt capture', async () => {
    const { c, calls } = await active();
    try {
        const revision = c.snapshot().revision;
        for (let n = 0; n < 3; n++) {
            assert.equal(c.participant('late-covered'), true);
            c.observe('in_call_recording');
        }
        assert.equal(c.snapshot().revision, revision);
        assert.equal(c.allowLive(), true);
        assert.deepEqual(calls, { start: 1, stop: 0, leave: 0 });
    } finally { c.dispose(); }
});

test('new Zoom session ID is covered only by a stable signed-in Zoom identity in trusted proof', async () => {
    const { c, calls } = await active({ zoomConfUserIds: ['approved-zoom-account'] });
    try {
        assert.equal(c.participant('new-session', { extra_data: { zoom: { guest: false, conf_user_id: 'approved-zoom-account' } } }), true);
        assert.equal(c.participant('new-session'), true);
        assert.equal(c.allowLive(), true);
        assert.equal(calls.stop, 0);
    } finally { c.dispose(); }
});

test('names, guessed email, anonymous Zoom guests and absent identity cannot authorize a late participant', async () => {
    for (const participant of [
        { name: 'Approved name', email: 'approved@synthetic.test' },
        { extra_data: { zoom: { guest: true, conf_user_id: 'approved-zoom-account' } } },
        { extra_data: { zoom: { guest: false, conf_user_id: 'unapproved-account' } } },
    ]) {
        const { c, calls } = await active({ zoomConfUserIds: ['approved-zoom-account'] });
        assert.equal(c.participant('unknown', participant), false);
        await c.safetyTask;
        assert.equal(c.snapshot().state, 'blocked');
        assert.deepEqual(calls, { start: 1, stop: 1, leave: 1 });
        c.dispose();
    }
});

test('expired or revoked proof remains closed even for a previously covered arrival', async () => {
    for (const reason of ['expired', 'revoked']) {
        const { c, expire } = await active();
        if (reason === 'expired') expire(); else c.fail('authorization_revoked');
        assert.equal(c.participant('late-covered'), false);
        await c.safetyTask;
        c.observe('in_call_recording');
        assert.equal(c.snapshot().state, 'blocked');
        assert.equal(c.allowProcessing(), false);
        c.dispose();
    }
});
