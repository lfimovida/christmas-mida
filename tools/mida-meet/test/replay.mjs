// Two meetings at once, replayed from two recorded Recall streams (test/fixtures/replay-{a,b}.jsonl)
// over the real /ws/recall websockets, with fake Recall/Azure. Asserts nothing crosses between them:
// transcript/decision/chat events, mute, what each avatar page says, and the minutes.
// (The old manual live-Azure replay is scripts/live-replay.mjs.)
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import WebSocket from 'ws';
import * as h from '../test-support/harness.mjs';

const fixtures = path.join(path.dirname(fileURLToPath(import.meta.url)), 'fixtures');
const stream = (k) => fs.readFileSync(path.join(fixtures, `replay-${k}.jsonl`), 'utf8').split('\n').filter(Boolean);
const finalTranscript = (k) => JSON.parse(fs.readFileSync(path.join(fixtures, `replay-${k}.recall-transcript.json`), 'utf8'));

async function replay(wsBase, sid, lines) {
    const ws = new WebSocket(`${wsBase}/ws/recall?token=${h.WEBHOOK_SECRET}&sid=${sid}`);
    await new Promise((r, j) => { ws.on('open', r); ws.on('error', j); });
    for (const l of lines) {
        ws.send(l);
        await h.sleep(1); // interleave the two streams
    }
    await h.sleep(50);
    ws.close();
}

const platform = await h.fakePlatform();
const recall = h.fakeRecall();
const media = new Map(); // url → body
const deps = h.fakeDeps({
    recall,
    fetchMedia: async (url) => (media.has(url) ? new Response(media.get(url)) : new Response('nope', { status: 404 })),
});
const w = await h.startWorker(deps);
after(async () => { await w.worker.close(); await platform.close(); });

test('two concurrent meetings replayed from two recorded streams do not cross-talk', { timeout: 30000 }, async () => {
    const A = h.uuidFor(101), B = h.uuidFor(202);
    const ra = await w.api('POST', '/api/meetings', h.createBody(A, platform));
    const rb = await w.api('POST', '/api/meetings', h.createBody(B, platform, { variant: 'web_4_core' }));
    assert.equal(ra.status, 201);
    assert.equal(rb.status, 201);
    const ma = w.worker.byUuid(A), mb = w.worker.byUuid(B);

    const avA = await h.connectAvatar(w.wsBase, ra.json.avatar_url);
    const avB = await h.connectAvatar(w.wsBase, rb.json.avatar_url);
    recall.setStatus(ra.json.bot_id, 'in_call_recording');
    recall.setStatus(rb.json.bot_id, 'in_call_recording');
    await w.worker.pollAll();

    await Promise.all([replay(w.wsBase, ma.sid, stream('a')), replay(w.wsBase, mb.sid, stream('b'))]);

    // Each meeting got its own recognizer, fed only its own audio.
    const audioBytes = (k) => stream(k).map((l) => JSON.parse(l)).filter((m) => m.event === 'audio_mixed_raw.data')
        .reduce((n, m) => n + Buffer.from(m.data.data.buffer, 'base64').length, 0);
    assert.equal(deps.createRecognizer.created.length, 2);
    assert.notEqual(ma.recognizer, mb.recognizer);
    assert.equal(ma.recognizer.pushed, audioBytes('a'));
    assert.equal(mb.recognizer.pushed, audioBytes('b'));

    await h.waitFor(() => platform.events(A, 'mida_said').some((e) => /carência/.test(e.text)), { what: 'answer in A' });
    await h.waitFor(() => platform.events(B, 'mida_said').some((e) => /prazo do processo Beta/.test(e.text)), { what: 'answer in B' });
    await Promise.all([ma.outbox.drained(), mb.outbox.drained()]);

    const textOf = (uuid, kind) => platform.events(uuid, kind).map((e) => `${e.speaker || ''}|${e.text}`).join('\n');
    // Transcript lines: all four utterances each, own speakers only.
    const ta = platform.events(A, 'transcript'), tb = platform.events(B, 'transcript');
    assert.equal(ta.length, 4);
    assert.equal(tb.length, 4);
    assert.deepEqual([...new Set(ta.map((e) => e.speaker))].sort(), ['Ana Alfa', 'Bruno Alfa']);
    assert.deepEqual([...new Set(tb.map((e) => e.speaker))].sort(), ['Carla Beta', 'Duarte Beta']);
    for (const kind of ['transcript', 'mida_said', 'decision', 'chat']) {
        assert.doesNotMatch(textOf(A, kind), /Beta/, `A ${kind} leaked from B`);
        assert.doesNotMatch(textOf(B, kind), /Alfa/, `B ${kind} leaked from A`);
    }
    assert.match(textOf(A, 'chat'), /documento Alfa/);
    assert.match(textOf(B, 'chat'), /ata Beta/);

    // Seq numbers are per meeting, gap-free, delivered once.
    for (const u of [A, B]) {
        const seqs = platform.events(u).map((e) => e.seq);
        assert.deepEqual(seqs, seqs.map((_, i) => i + 1));
    }

    // Mute: "Mida, silêncio." was said in B only.
    assert.equal(ma.meta.muted, false);
    assert.equal(mb.meta.muted, true);
    assert.ok(platform.events(B, 'decision').some((e) => e.decision === 'muted'));
    assert.ok(!platform.events(A, 'decision').some((e) => e.decision === 'muted'));
    assert.equal((await w.api('GET', `/api/meetings/${A}`)).json.muted, false);
    assert.equal((await w.api('GET', `/api/meetings/${B}`)).json.muted, true);

    // Each avatar page only spoke its own meeting's answers.
    assert.ok(avA.spoken.some((t) => /carência/.test(t)));
    assert.ok(!avA.spoken.some((t) => /Beta/.test(t)));
    assert.ok(!avB.spoken.some((t) => /Alfa/.test(t)));

    // End both calls; Recall's pt transcripts are ready → minutes per meeting.
    for (const [k, r] of [['a', ra], ['b', rb]]) {
        const tUrl = `https://recall.test/${r.json.bot_id}/transcript.json`;
        media.set(tUrl, JSON.stringify(finalTranscript(k)));
        recall.setMedia(r.json.bot_id, { transcriptUrl: tUrl });
        recall.setStatus(r.json.bot_id, 'call_ended');
        recall.setStatus(r.json.bot_id, 'done');
    }
    await w.worker.pollAll();
    await Promise.all([ma.outbox.drained(), mb.outbox.drained()]);

    const [minA] = platform.of(A, 'minutes'), [minB] = platform.of(B, 'minutes');
    assert.ok(minA && minB, 'both minutes delivered');
    assert.equal(minA.transcript_ready, true);
    assert.equal(minA.source, 'Recall (final)');
    assert.match(minA.minutes_text, /proposta Alfa/);
    assert.doesNotMatch(minA.minutes_text, /Beta/);
    assert.match(minB.minutes_text, /processo Beta fecha/);
    assert.doesNotMatch(minB.minutes_text, /Alfa/);
    assert.deepEqual(minA.decisions.filter((d) => /decidido/.test(d)).length, 1);
    assert.match(minA.decisions[0], /Alfa/);
    assert.match(minB.decisions[0], /Beta/);

    // Final state callbacks: ended, with each meeting's own usage.
    const lastA = platform.of(A, 'state').at(-1), lastB = platform.of(B, 'state').at(-1);
    assert.equal(lastA.status, 'ended');
    assert.equal(lastA.usage.variant, 'web_gpu');
    assert.equal(lastB.usage.variant, 'web_4_core');
    assert.ok(lastA.usage.stt_seconds >= 2 && lastB.usage.stt_seconds >= 2);
    assert.ok(lastA.usage.llm_tokens > 0 && lastA.usage.tts_chars > 0);
    // Callbacks carry each meeting's own token.
    for (const r of platform.received) {
        const uuid = r.body.uuid;
        assert.equal(r.auth, `Bearer cb-${uuid.slice(0, 8)}`);
    }
});
