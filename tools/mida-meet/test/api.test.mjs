// Platform API: bearer auth, create → fake Recall → state callbacks, actions routed to the right
// meeting, artifacts, healthz. Fake Recall/Azure only (test-support/harness.mjs).
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import crypto from 'node:crypto';
import * as h from '../test-support/harness.mjs';

const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const media = new Map();
const deps = h.fakeDeps({ recall, fetchMedia: async (url) => (media.has(url) ? new Response(media.get(url)) : new Response('', { status: 404 })) });
const w = await h.startWorker(deps);
after(async () => { await w.worker.close(); await platform.close(); });

test('every /api route answers 401 without the bearer token', async () => {
    const u = h.uuidFor(1);
    const routes = [['POST', '/api/meetings'], ['GET', `/api/meetings/${u}`], ['POST', `/api/meetings/${u}/actions`], ['GET', `/api/meetings/${u}/artifacts/transcript`]];
    for (const [method, p] of routes) {
        for (const token of [null, 'wrong-token', h.WORKER_TOKEN + 'x']) {
            const r = await w.api(method, p, method === 'POST' ? { action: 'mute' } : undefined, token);
            assert.equal(r.status, 401, `${method} ${p} with ${token}`);
        }
        const basic = await fetch(w.base + p, { method, headers: { authorization: 'Basic ' + Buffer.from('andre:' + h.WORKER_TOKEN).toString('base64') } });
        assert.equal(basic.status, 401);
    }
    assert.equal(recall.calls.create.length, 0);
});

test('the prototype admin panel is not served by default; healthz is public and counts meetings', async () => {
    assert.equal((await fetch(w.base + '/')).status, 404);
    assert.equal((await fetch(w.base + '/meetings')).status, 404);
    const hz = await (await fetch(w.base + '/healthz')).json();
    assert.equal(hz.ok, true);
    assert.equal(typeof hz.meetings.live, 'number');
});

test('create validates its input (422) and never calls Recall on bad input', async () => {
    const before = recall.calls.create.length;
    const bad = [
        { ...h.createBody(h.uuidFor(2), platform), uuid: 'not-a-uuid' },
        { ...h.createBody(h.uuidFor(2), platform), join_url: 'http://zoom.us/j/1' },
        { ...h.createBody(h.uuidFor(2), platform), variant: 'web_8_core' },
        { ...h.createBody(h.uuidFor(2), platform), callback_url: 'ftp://x' },
        { ...h.createBody(h.uuidFor(2), platform), callback_token: '' },
        { ...h.createBody(h.uuidFor(2), platform), language: 'portuguese' },
    ];
    for (const body of bad) assert.equal((await w.api('POST', '/api/meetings', body)).status, 422, JSON.stringify(body));
    assert.equal(recall.calls.create.length, before);
});

test('create → Recall bot (EU base, variant, avatar page) → state callbacks joining/live/ended with usage', async () => {
    assert.match(h.lib.config.config.recall.base, /^https:\/\/eu-central-1\.recall\.ai\//);
    const u = h.uuidFor(3);
    const r = await w.api('POST', '/api/meetings', h.createBody(u, platform, { variant: 'web_4_core' }));
    assert.equal(r.status, 201);
    assert.match(r.json.bot_id, /^bot-/);
    const av = new URL(r.json.avatar_url);
    assert.equal(av.pathname, '/avatar');
    assert.equal(av.searchParams.get('mode'), '2d'); // 4-core bot → 2D portrait
    const payload = recall.calls.create.at(-1);
    assert.equal(payload.variant.zoom, 'web_4_core');
    assert.equal(payload.meeting_url, `https://zoom.us/j/${u.slice(0, 8)}`);
    assert.equal(payload.output_media.camera.config.url, r.json.avatar_url);
    assert.ok(!JSON.stringify(payload).includes(`cb-${u.slice(0, 8)}`), 'callback token never goes to Recall');

    // Retrying the same create is idempotent: same bot, no second Recall call.
    const n = recall.calls.create.length;
    const again = await w.api('POST', '/api/meetings', h.createBody(u, platform, { variant: 'web_4_core' }));
    assert.equal(again.status, 201);
    assert.equal(again.json.existing, true);
    assert.equal(again.json.bot_id, r.json.bot_id);
    assert.equal(recall.calls.create.length, n);
    assert.equal((await w.api('POST', '/api/meetings', h.createBody(u, platform, { join_url: 'https://zoom.us/j/other' }))).status, 409);

    // The avatar page itself still answers with its per-meeting token only.
    assert.equal((await fetch(`${w.base}${av.pathname}${av.search}`)).status, 200);
    assert.equal((await fetch(`${w.base}/avatar?s=${av.searchParams.get('s')}&t=wrong`)).status, 403);

    const m = w.worker.byUuid(u);
    for (const code of ['joining_call', 'in_call_recording']) {
        recall.setStatus(r.json.bot_id, code);
        await w.worker.pollAll();
    }
    await m.handleUtterance('Ana', 'Mida, olá?');
    await m.chain;
    recall.setStatus(r.json.bot_id, 'call_ended');
    await w.worker.pollAll();
    await m.outbox.drained();

    const states = platform.of(u, 'state');
    assert.deepEqual([...new Set(states.map((s) => s.status))], ['joining', 'live', 'ended']);
    const last = states.at(-1);
    assert.equal(last.bot_id, r.json.bot_id);
    assert.ok(last.started_at && last.ended_at);
    assert.equal(last.usage.variant, 'web_4_core');
    assert.ok(last.usage.llm_tokens > 0, 'LLM tokens counted from Azure usage');
    assert.equal(last.usage.tts_chars, 0); // no avatar page connected: the answer went to the chat, no TTS
    assert.deepEqual(last.usage.estimated, ['recall_seconds']);
    assert.ok(platform.received.filter((x) => x.body.uuid === u).every((x) => x.auth === `Bearer cb-${u.slice(0, 8)}`));

    const st = await w.api('GET', `/api/meetings/${u}`);
    assert.equal(st.status, 200);
    assert.equal(st.json.status, 'ended');
    assert.ok(!JSON.stringify(st.json).includes(av.searchParams.get('t')), 'state never exposes the avatar token');
    assert.ok(!JSON.stringify(st.json).includes(`cb-${u.slice(0, 8)}`), 'state never exposes the callback token');
});

test('Recall refusing the bot requires artifact ACK and a fresh generation before another bot', async () => {
    const failing = h.fakeRecall({ failCreate: true });
    const original = deps.recall;
    deps.recall = failing;
    const u = h.uuidFor(4);
    try {
        const r = await w.api('POST', '/api/meetings', h.createBody(u, platform));
        assert.equal(r.status, 502);
        assert.equal(r.json.status, 'failed');
    } finally {
        deps.recall = original;
    }
    await w.worker.byUuid(u).outbox.drained();
    assert.equal(platform.of(u, 'state').at(-1).status, 'failed');
    assert.ok(platform.events(u, 'error').some((e) => /create bot failed/.test(e.text)));
    const retry = await w.api('POST', '/api/meetings', h.createBody(u, platform));
    assert.equal(retry.status, 409);
    const generation = crypto.randomUUID();
    assert.equal((await w.api('POST', '/api/meetings', h.createBody(u, platform, { generation }))).status, 409);
    const manifest = (await w.api('GET', `/api/meetings/${u}/manifest`)).json;
    assert.equal((await w.api('POST', `/api/meetings/${u}/ack`, { artifacts: manifest.artifacts })).status, 200);
    assert.equal((await w.api('POST', '/api/meetings', h.createBody(u, platform, { generation }))).status, 201);
});

test('actions go to the meeting named in the URL and nowhere else', async () => {
    const A = h.uuidFor(5), B = h.uuidFor(6);
    const ra = await w.api('POST', '/api/meetings', h.createBody(A, platform));
    const rb = await w.api('POST', '/api/meetings', h.createBody(B, platform));
    const avA = await h.connectAvatar(w.wsBase, ra.json.avatar_url);
    const avB = await h.connectAvatar(w.wsBase, rb.json.avatar_url);
    const act = (u, action, extra = {}) => w.api('POST', `/api/meetings/${u}/actions`, { action, ...extra });

    assert.equal((await act(A, 'mute')).status, 200);
    assert.equal((await w.api('GET', `/api/meetings/${A}`)).json.muted, true);
    assert.equal((await w.api('GET', `/api/meetings/${B}`)).json.muted, false);

    assert.equal((await act(B, 'suggestions_off')).json.state.suggestions, false);
    assert.equal((await w.api('GET', `/api/meetings/${A}`)).json.suggestions, true);

    await act(B, 'say', { text: 'Só para a reunião B.' });
    await h.waitFor(() => avB.spoken.includes('Só para a reunião B.'), { what: 'B avatar speaks' });
    assert.ok(!avA.spoken.includes('Só para a reunião B.'));

    await act(A, 'simulate', { text: 'Isto foi dito na A.', speaker: 'Ana' });
    await Promise.all([w.worker.byUuid(A).outbox.drained(), w.worker.byUuid(B).outbox.drained()]);
    assert.ok(platform.events(A, 'transcript').some((e) => e.text === 'Isto foi dito na A.' && e.speaker === 'Ana'));
    assert.ok(!platform.events(B, 'transcript').some((e) => e.text === 'Isto foi dito na A.'));

    assert.equal((await act(A, 'leave')).status, 200);
    assert.deepEqual(recall.calls.leave, [ra.json.bot_id]);

    assert.equal((await act(A, 'unmute')).json.state.muted, false);
    assert.equal((await act(A, 'dance')).status, 422);
    assert.equal((await act(A, 'say')).status, 422);
    assert.equal((await act(h.uuidFor(999), 'mute')).status, 404);
    assert.equal((await act('nope', 'mute')).status, 404);
    assert.ok(platform.of(A, 'state').some((s) => s.muted === true));
    assert.ok(platform.of(B, 'state').every((s) => s.muted === false));
    avA.ws.close();
    avB.ws.close();
});

test('artifacts: transcript, minutes and recording stream to the platform once they exist', async () => {
    const u = h.uuidFor(7);
    const r = await w.api('POST', '/api/meetings', h.createBody(u, platform));
    const art = (kind, token) => w.api('GET', `/api/meetings/${u}/artifacts/${kind}`, undefined, token);
    for (const kind of ['transcript', 'minutes', 'recording']) assert.equal((await art(kind)).status, 404);
    assert.equal((await art('secrets')).status, 404);
    assert.equal((await art('transcript', null)).status, 401);

    await w.worker.byUuid(u).handleUtterance('Rui', 'Ficou decidido rever os seguros.');
    const t = await art('transcript');
    assert.equal(t.status, 200);
    assert.match(t.text, /Rui: Ficou decidido rever os seguros\./);

    const vUrl = `https://recall.test/${r.json.bot_id}/video.mp4`;
    media.set(vUrl, 'fake-mp4-bytes');
    recall.setMedia(r.json.bot_id, { videoUrl: vUrl });
    recall.setStatus(r.json.bot_id, 'done');
    w.worker.byUuid(u).meta.endedAt = new Date(Date.now() - 3600_000).toISOString(); // transcript wait over
    await w.worker.pollAll();
    const generation = w.worker.byUuid(u).meta.generation;
    const rec = await fetch(`${w.base}/api/meetings/${u}/artifacts/recording?generation=${encodeURIComponent(generation)}`, { headers: { authorization: `Bearer ${h.WORKER_TOKEN}` } });
    assert.equal(rec.status, 200);
    assert.equal(rec.headers.get('content-type'), 'video/mp4');
    assert.equal(await rec.text(), 'fake-mp4-bytes');
    const min = await art('minutes');
    assert.equal(min.status, 200);
    assert.match(min.text, /# Ata/);
    assert.ok(!min.text.includes('zoom.us'), 'minutes name the meeting by title, not by its join link');
    await w.worker.byUuid(u).outbox.drained();
    const [minutes] = platform.of(u, 'minutes');
    assert.equal(minutes.transcript_ready, false); // no Recall transcript: live Azure lines after the wait
    assert.deepEqual(minutes.tasks[0], { text: 'Ficou decidido rever os seguros. (00:00)', owner: null, due: null });
    assert.ok(fs.existsSync(h.lib.store.file(w.worker.byUuid(u).sid, 'recording.mp4')));
});

test('minutes wait for the Recall pt transcript before falling back to the live one', async () => {
    const u = h.uuidFor(8);
    const r = await w.api('POST', '/api/meetings', h.createBody(u, platform));
    const m = w.worker.byUuid(u);
    await m.handleUtterance('Rui', 'Uma frase ao vivo.');
    recall.setStatus(r.json.bot_id, 'done');
    await w.worker.pollAll();
    await m.outbox.drained();
    assert.equal(platform.of(u, 'minutes').length, 0, 'no minutes yet: transcript still being processed');
    assert.equal(m.meta.finalReport, undefined);
});
