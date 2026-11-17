// Platform authority (André 29/10): the organiser's declaration on the platform is the capture
// authority. These tests run the real worker against a fake platform /authority endpoint that signs
// like lf-seguros-web's MidaMeetAuthorityController.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import http from 'node:http';
import * as h from '../test-support/harness.mjs';
const { platformAuthority, signBody, SIGNATURE_HEADER, platformAuthorityConfigured } = await import('../lib/platform-authority.js');
const { CaptureControl } = await import('../lib/capture-control.js');

const KEY = h.WORKER_TOKEN;
const evidence = 'c'.repeat(64);
function proofFor(req, extra = {}) {
    return { verified: true, operation: req.operation, uuid: req.uuid, generation: req.generation, botId: req.bot_id,
        expiresAt: new Date(Date.now() + 300000).toISOString(), evidenceHash: evidence, authorityId: 'lf-platform-organizer',
        policyVersion: 'lf-organizer-attestation-v1', noticeVersion: 'mida-organizer-authority-v1', participantIds: [], zoomConfUserIds: [],
        admissionsControlled: false, postProcessingAllowed: true,
        organiserAttestation: { procedure: 'organiser-notice-v1', attestedAt: new Date(Date.now() - 1000).toISOString(), evidenceHash: evidence },
        nonce: req.nonce, ...extra };
}

/** Fake platform: answers /authority with `decide(req)` → {status, body, sign?}; other callbacks get 200. */
async function authorityPlatform() {
    const seen = [];
    const state = { decide: (req) => ({ status: 200, body: proofFor(req) }) };
    const server = http.createServer((req, res) => {
        let raw = '';
        req.on('data', (c) => { raw += c; });
        req.on('end', () => {
            if (!req.url.split('?')[0].endsWith('/authority')) { res.writeHead(200, { 'content-type': 'application/json' }).end('{"ok":true}'); return; }
            const body = JSON.parse(raw || '{}');
            seen.push({ body, auth: req.headers.authorization, signatureOk: req.headers[SIGNATURE_HEADER] === signBody(KEY, raw) });
            const { status, body: out, sign = true, nonce = body.nonce } = state.decide(body);
            const text = JSON.stringify(out);
            const headers = { 'content-type': 'application/json' };
            if (sign) headers[SIGNATURE_HEADER] = signBody(KEY, `${nonce}.${text}`);
            res.writeHead(status, headers).end(text);
        });
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    const base = `http://127.0.0.1:${server.address().port}`;
    return { base, seen, state, callbackUrl: (uuid) => `${base}/api/mida-meet/${uuid}`,
        close: () => new Promise((r) => { server.closeAllConnections?.(); server.close(() => r()); }) };
}

function controlledRecall() {
    const recall = h.fakeRecall();
    const starts = [];
    recall.startRecording = async (id, body, permit) => {
        starts.push({ id, permit });
        recall.setStatus(id, 'in_call_recording');
    };
    return { recall, starts };
}

let platform, w;
after(async () => { await w?.worker.close(); await platform?.close(); });

async function boot() {
    await w?.worker.close();
    platform ??= await authorityPlatform();
    const { recall, starts } = controlledRecall();
    const deps = platformAuthority(h.fakeDeps({ syntheticOnly: false, recall }), { intervalMs: 3600000, timeoutMs: 2000 });
    w = await h.startWorker(deps);
    deps.attachWorker(w.worker);
    return { recall, starts, deps };
}

async function joined(n, recall) {
    const uuid = h.uuidFor(n), body = h.createBody(uuid, platform, { capture_mode: 'controlled' });
    const created = await w.api('POST', '/api/meetings', body);
    assert.equal(created.status, 201, JSON.stringify(created.json));
    const m = w.worker.byUuid(uuid);
    recall.setStatus(m.meta.botId, 'in_call_not_recording');
    await m.poll();
    assert.equal(m.captureControl.snapshot().state, 'awaiting_authorization');
    return { uuid, m, body };
}

test('organiser authority: join and capture go through the signed platform check', async () => {
    const { recall, starts } = await boot();
    platform.seen.length = 0;
    const { m, body } = await joined(31001, recall);
    const join = platform.seen.find((s) => s.body.operation === 'join');
    assert.ok(join, 'join asked the platform');
    assert.equal(join.signatureOk, true, 'request signed with the worker token');
    assert.equal(join.auth, `Bearer ${body.callback_token}`, 'per-meeting callback token');
    assert.equal(join.body.bot_id, null);
    const started = await w.api('POST', `/api/meetings/${m.meta.uuid}/actions`, { action: 'start_capture', request_id: 'cap-1' });
    assert.equal(started.status, 200, JSON.stringify(started.json));
    await m.poll();
    assert.equal(m.captureControl.snapshot().state, 'capturing');
    assert.equal(starts.length, 1);
    // Join notice in the meeting chat, once per session.
    await h.waitFor(() => recall.calls.chat.length > 0, { what: 'join notice' });
    assert.deepEqual(recall.calls.chat.map((c) => c.message), ['Olá, sou a Mida, assistente da L&F. Esta reunião está a ser gravada e transcrita a pedido do organizador. Se não concordar, avise o organizador.']);
    const capture = platform.seen.find((s) => s.body.operation === 'capture');
    assert.equal(capture.body.bot_id, m.meta.botId, 'capture is bound to the bot');
    // The organiser's declaration covers the room: an unknown participant does not block.
    assert.equal(m.captureControl.participant('participant-not-in-any-list'), true);
    assert.equal(m.captureControl.snapshot().state, 'capturing');
});

test('André 30/10: with automatic start, capture begins on admission through the platform capture check, once', async () => {
    const { recall, starts } = await boot();
    h.lib.config.config.autoCapture = true;
    try {
        platform.seen.length = 0;
        const { m } = await joined(31020, recall);
        await h.waitFor(() => m.captureControl.snapshot().state !== 'awaiting_authorization' && !m.captureControl.startTask, { what: 'automatic start' });
        await m.poll();
        assert.equal(m.captureControl.snapshot().state, 'capturing');
        assert.equal(starts.length, 1);
        const capture = platform.seen.filter((s) => s.body.operation === 'capture');
        assert.equal(capture.length, 1, 'one capture check, no button press');
        assert.equal(capture[0].body.bot_id, m.meta.botId);
        m.onStatus('in_call_recording');
        assert.equal(starts.length, 1, 'later status changes do not start again');
    } finally { h.lib.config.config.autoCapture = false; }
});

test('André 30/10: a platform denial of the automatic start records nothing and blocks', async () => {
    const { recall, starts } = await boot();
    h.lib.config.config.autoCapture = true;
    try {
        platform.state.decide = (req) => req.operation === 'capture'
            ? { status: 423, body: { verified: false, operation: req.operation, reason: 'information_not_ready' } } : { status: 200, body: proofFor(req) };
        const before = starts.length;
        const { m } = await joined(31021, recall);
        await h.waitFor(() => m.captureControl.snapshot().state === 'blocked', { what: 'denied automatic start blocks' });
        assert.equal(starts.length, before, 'no provider recording started');
    } finally {
        h.lib.config.config.autoCapture = false;
        platform.state.decide = (req) => ({ status: 200, body: proofFor(req) });
    }
});

test('lease renews while verified and a signed denial (revocation) stops capture', async () => {
    const { recall } = await boot();
    const { m } = await joined(31002, recall);
    await w.api('POST', `/api/meetings/${m.meta.uuid}/actions`, { action: 'start_capture', request_id: 'cap-2' });
    await m.poll();
    assert.equal(m.captureControl.snapshot().state, 'capturing');
    const before = m.captureControl.grant.expiresAt;
    await new Promise((r) => setTimeout(r, 5));
    await m.captureControl.renew();
    assert.equal(platform.seen.at(-1).body.operation, 'lease');
    assert.equal(platform.seen.at(-1).body.phase, 'live');
    assert.ok(Date.parse(m.captureControl.grant.expiresAt) >= Date.parse(before));

    // Unreachable/unsigned authority: nothing renewed, capture continues until the grant lapses.
    platform.state.decide = (req) => ({ status: 200, body: proofFor(req), sign: false });
    await m.captureControl.renew();
    assert.equal(m.captureControl.snapshot().state, 'capturing');

    platform.state.decide = (req) => ({ status: 423, body: { verified: false, operation: req.operation, reason: 'authority_revoked' } });
    w.worker.authorityTick();
    await h.waitFor(() => m.captureControl.snapshot().state === 'blocked', { what: 'revocation blocks capture' });
    assert.equal(m.captureControl.snapshot().reason, 'authorization_revoked');
    await h.waitFor(() => recall.calls.stop.includes(m.meta.botId), { what: 'provider recording stopped' });
    platform.state.decide = (req) => ({ status: 200, body: proofFor(req) });
});

test('denied or unverifiable join creates no bot (423)', async () => {
    const { recall } = await boot();
    for (const [n, decide] of [
        [31003, (req) => ({ status: 423, body: { verified: false, reason: 'organizer_authority_missing' } })],
        [31004, (req) => ({ status: 200, body: proofFor(req), sign: false })],
        [31005, (req) => ({ status: 200, body: proofFor(req), nonce: 'replayed-nonce-from-another-request' })],
        [31006, (req) => ({ status: 200, body: proofFor(req, { generation: crypto.randomUUID() }) })],
        [31007, (req) => ({ status: 500, body: { error: 'boom' } })],
    ]) {
        platform.state.decide = decide;
        const before = recall.calls.create.length;
        const uuid = h.uuidFor(n);
        const res = await w.api('POST', '/api/meetings', h.createBody(uuid, platform, { capture_mode: 'controlled' }));
        assert.equal(res.status, 423, `case ${n}: ${JSON.stringify(res.json)}`);
        assert.equal(res.json.error_code, 'provider_pre_capture_unverified');
        assert.equal(recall.calls.create.length, before, `case ${n}: no bot`);
    }
    platform.state.decide = (req) => ({ status: 200, body: proofFor(req) });
});

test('capture refused by the platform blocks without a provider start', async () => {
    const { recall, starts } = await boot();
    const { m } = await joined(31008, recall);
    platform.state.decide = (req) => req.operation === 'capture'
        ? { status: 423, body: { verified: false, reason: 'bot_mismatch' } } : { status: 200, body: proofFor(req) };
    const res = await w.api('POST', `/api/meetings/${m.meta.uuid}/actions`, { action: 'start_capture', request_id: 'cap-3' });
    assert.equal(res.status, 423);
    assert.equal(starts.length, 0);
    assert.equal(m.captureControl.snapshot().state, 'blocked');
    platform.state.decide = (req) => ({ status: 200, body: proofFor(req) });
});

test('awaiting check: a denial while waiting in the room blocks the meeting', async () => {
    const { recall } = await boot();
    const { m } = await joined(31009, recall);
    platform.state.decide = (req) => req.operation === 'awaiting'
        ? { status: 410, body: { verified: false, reason: 'meeting_gone' } } : { status: 200, body: proofFor(req) };
    w.worker.authorityTick();
    await h.waitFor(() => m.captureControl.snapshot().state === 'blocked', { what: 'awaiting denial blocks' });
    platform.state.decide = (req) => ({ status: 200, body: proofFor(req) });
});

test('attested proof must be honest: admissions claim or foreign evidence is rejected', async () => {
    for (const bad of [{ admissionsControlled: true, participantIds: [] }, { organiserAttestation: { procedure: 'organiser-notice-v1', attestedAt: new Date().toISOString(), evidenceHash: 'd'.repeat(64) } }]) {
        const meta = { uuid: h.uuidFor(31010), generation: crypto.randomUUID(), botId: 'bot-x', platform: 'zoom' };
        const verify = async (ctx) => ({ ...proofFor({ operation: ctx.operation, uuid: ctx.uuid, generation: ctx.generation, bot_id: ctx.botId }), ...bad });
        const provider = { startRecording: async () => { throw new Error('must not start'); }, getBot: async () => null };
        const control = new CaptureControl({ meta, save: () => {}, provider, verify });
        control.capture.state = 'awaiting_authorization';
        await assert.rejects(control.start({ generation: meta.generation, request_id: 'r1' }));
        assert.equal(control.snapshot().state, 'blocked');
        assert.equal(control.snapshot().reason, 'invalid_authorization_proof');
        control.dispose();
    }
});

test('production wiring needs callback origins and the worker token', () => {
    assert.equal(platformAuthorityConfigured({ workerToken: KEY, callbackOrigins: ['https://lf.example'] }), true);
    assert.equal(platformAuthorityConfigured({ workerToken: KEY, callbackOrigins: [] }), false);
    assert.equal(platformAuthorityConfigured({ workerToken: '', callbackOrigins: ['https://lf.example'] }), false);
    assert.throws(() => platformAuthority({}, { key: '' }));
});
