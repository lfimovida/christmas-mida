import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import WebSocket from 'ws';
import { lib, startWorker, fakePlatform, createBody, uuidFor, waitFor, signedRecallHeaders, MARKER, WORKER_TOKEN } from '../test-support/harness.mjs';
import { syntheticGlb, syntheticPng } from '../test-support/synthetic-assets.mjs';
import { inventoryAssets } from '../lib/assets.js';

const childScript = fileURLToPath(new URL('../test-support/crash-child.mjs', import.meta.url));
const threeRoot = fileURLToPath(new URL('../node_modules/three', import.meta.url));

async function startChild(t) {
    const child = spawn(process.execPath, [childScript], { stdio: ['ignore', 'pipe', 'pipe'] });
    const state = { exited: null };
    child.on('exit', (code, signal) => { state.exited = { code, signal }; });
    t.after(() => child.kill('SIGKILL'));
    const info = await new Promise((resolve, reject) => {
        let out = '';
        const timer = setTimeout(() => reject(Error('child did not start')), 15000);
        child.stdout.on('data', (c) => {
            out += c;
            const line = out.split('\n').find((l, i, all) => l.startsWith('{"port"') && i < all.length - 1);
            if (line) { clearTimeout(timer); resolve(JSON.parse(line)); }
        });
        child.on('exit', () => reject(Error('child exited before start')));
    });
    return { ...info, state };
}

const rawExchange = (port, bytes) => new Promise((resolve) => {
    const socket = net.connect(port, '127.0.0.1');
    let reply = '';
    socket.setTimeout(3000, () => socket.destroy());
    socket.on('error', () => resolve(reply));
    socket.on('data', (c) => { reply += c; });
    socket.on('close', () => resolve(reply));
    socket.on('connect', () => socket.write(bytes));
});

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const alive = async (child) => {
    await sleep(300);
    if (child.state.exited !== null) return false;
    try { return (await fetch(`http://127.0.0.1:${child.port}/healthz`)).status === 200; } catch { return false; }
};

test('an upgrade request with an unparsable target gets a complete 400 and the worker keeps running', async (t) => {
    const child = await startChild(t);
    const reply = await rawExchange(child.port, 'GET // HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: c3ludGhldGljLXdzLWtleQ==\r\n\r\n');
    assert.match(reply, /^HTTP\/1\.1 400 Bad Request\r\n/);
    assert.ok(reply.endsWith('\r\n\r\n'));
    assert.ok(await alive(child), 'worker process must stay alive and answer /healthz');
});

test('a reserved-bit frame on an authenticated avatar socket does not crash the worker', async (t) => {
    const child = await startChild(t);
    assert.ok(child.avatarUrl, `meeting create failed (${child.status})`);
    const u = new URL(child.avatarUrl);
    const socket = net.connect(child.port, '127.0.0.1');
    t.after(() => socket.destroy());
    socket.on('error', () => {});
    await new Promise((r) => socket.on('connect', r));
    socket.write(`GET /ws/avatar?s=${u.searchParams.get('s')}&t=${u.searchParams.get('t')} HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: ${crypto.randomBytes(16).toString('base64')}\r\n\r\n`);
    const head = await new Promise((resolve) => socket.once('data', (c) => resolve(c.toString())));
    assert.match(head, /^HTTP\/1\.1 101 /);
    // FIN + RSV1 + text opcode, masked, 1-byte payload: invalid without a negotiated extension.
    socket.write(Buffer.from([0xc1, 0x81, 1, 2, 3, 4, 0x61 ^ 1]));
    assert.ok(await alive(child), 'worker process must stay alive and answer /healthz');
});

test('unknown /assets paths read no files and verified availability is memoised until a file changes', async (t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-assets-'));
    const previous = lib.config.config.assetsDir;
    t.after(() => { lib.config.config.assetsDir = previous; fs.rmSync(root, { recursive: true, force: true }); });
    fs.writeFileSync(path.join(root, 'mida-fallback.png'), syntheticPng());
    fs.writeFileSync(path.join(root, 'mida.glb'), syntheticGlb());
    fs.writeFileSync(path.join(root, 'manifest.json'), JSON.stringify(inventoryAssets(root, threeRoot)));
    lib.config.config.assetsDir = root;
    const w = await startWorker();
    t.after(() => w.worker.close());

    let reads = 0;
    const original = fs.readFileSync;
    fs.readFileSync = function (file, ...rest) { reads++; return original.call(this, file, ...rest); };
    t.after(() => { fs.readFileSync = original; });

    for (const p of ['/assets/does-not-exist', '/assets/manifest.json', '/assets/x/y', '/vendor/three/nope.js']) {
        assert.equal((await fetch(w.base + p)).status, 404);
    }
    assert.equal(reads, 0, 'unknown paths must not read any file');

    assert.equal((await fetch(w.base + '/assets/mida.glb')).status, 200);
    assert.ok(reads > 0, 'first known request verifies the files');
    reads = 0;
    assert.equal((await fetch(w.base + '/assets/mida.glb')).status, 200);
    assert.equal((await fetch(w.base + '/assets/mida-fallback.png')).status, 200);
    assert.equal((await fetch(w.base + '/vendor/three/build/three.module.js')).status, 200);
    assert.equal(reads, 0, 'unchanged files are not re-read or re-hashed');

    const glb = path.join(root, 'mida.glb');
    const good = fs.readFileSync(glb);
    const stat = fs.statSync(glb);
    const tampered = Buffer.from(good);
    tampered[tampered.length - 1] ^= 0xff; // same size, different bytes
    fs.writeFileSync(glb, tampered);
    fs.utimesSync(glb, stat.atime, new Date(stat.mtimeMs + 5000));
    assert.equal((await fetch(w.base + '/assets/mida.glb')).status, 404, 'a same-size rewrite is verified again');
    fs.writeFileSync(glb, 'corrupted synthetic model');
    assert.equal((await fetch(w.base + '/assets/mida.glb')).status, 404, 'a changed file is verified again');
});

test('clients that reset the connection during the rejection reply do not crash the worker', async (t) => {
    const child = await startChild(t);
    const headers = 'Host: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: c3ludGhldGljLXdzLWtleQ==\r\n\r\n';
    for (const target of ['//', '/ws/avatar?s=x&t=y']) {
        for (let i = 0; i < 50; i++) {
            await new Promise((resolve) => {
                const socket = net.connect(child.port, '127.0.0.1');
                socket.on('error', () => {});
                socket.on('close', resolve);
                socket.on('connect', () => { socket.write(`GET ${target} HTTP/1.1\r\n${headers}`); socket.resetAndDestroy(); });
            });
        }
    }
    assert.ok(await alive(child), 'worker process must stay alive and answer /healthz');
});

const openRecallSocket = async (t, url, options) => {
    const ws = new WebSocket(url, options);
    t.after(() => ws.terminate());
    // Only a completed upgrade exercises the frame handlers: a refused handshake must fail the test, not skip it.
    await new Promise((resolve, reject) => {
        ws.once('open', resolve);
        ws.once('unexpected-response', (_req, res) => reject(Error(`recall upgrade rejected with HTTP ${res.statusCode}`)));
        ws.once('error', reject);
    });
    return ws;
};

test('a recall websocket frame that is JSON null does not crash the worker', async (t) => {
    const child = await startChild(t);
    const [a] = child.meetings;
    const ws = await openRecallSocket(t, `ws://127.0.0.1:${child.port}/ws/recall?sid=${a.sid}&generation=${a.generation}&token=${child.webhookSecret}`);
    for (const frame of ['null', '1', '"x"']) ws.send(frame);
    ws.send(JSON.stringify({ event: 'transcript.data', data: { bot: { id: a.botId }, data: { participant: { id: 1, name: 'Participante sintético' }, words: [{ text: 'VALIDO-depois-de-null' }] } } }));
    assert.ok(await alive(child), 'worker process must stay alive and answer /healthz');
    assert.equal(ws.readyState, WebSocket.OPEN, 'the socket survives the malformed frames');
    const res = await fetch(`http://127.0.0.1:${child.port}/api/meetings/${a.uuid}/artifacts/transcript?generation=${a.generation}`, { headers: { authorization: `Bearer ${WORKER_TOKEN}` } });
    assert.equal(res.status, 200);
    assert.match(await res.text(), /VALIDO-depois-de-null/, 'a valid event after the malformed frames is still processed');
});

test('adversarial JSON types on the platform API are rejected and neither meeting loses the worker', async (t) => {
    const child = await startChild(t);
    const [a, b] = child.meetings;
    assert.ok(a.botId && b.botId, `synthetic meetings not created (${a.status}, ${b.status})`);
    const call = async (method, p, body) => {
        try {
            const res = await fetch(`http://127.0.0.1:${child.port}${p}`, { method, headers: { authorization: `Bearer ${WORKER_TOKEN}`, 'content-type': 'application/json' }, body: body && JSON.stringify(body) });
            await res.arrayBuffer();
            return res.status;
        } catch { return 'connection lost'; }
    };
    const platform = { callbackUrl: (uuid) => `${child.callbackBase}/api/mida-meet/meetings/${uuid}` };
    const fresh = uuidFor(663);
    const valid = createBody(fresh, platform);
    const bad = { toString: null }; // String(bad) throws
    for (const [field, value] of [['uuid', bad], ['uuid', [fresh]], ['language', bad], ['join_at', bad], ['generation', bad], ['platform', bad]]) {
        assert.equal(await call('POST', '/api/meetings', { ...valid, [field]: value }), 422, `create with ${field}=${JSON.stringify(value)}`);
        assert.ok(await alive(child), `worker survives create with ${field}=${JSON.stringify(value)}`);
    }
    const actions = `/api/meetings/${a.uuid}/actions`;
    // Each bad type answers exactly like the same request without a usable value.
    for (const [label, badBody, reference] of [
        ['action', { action: bad }, {}],
        ['text', { action: 'mute', text: bad }, { action: 'mute' }],
        ['generation', { action: 'mute', generation: bad }, { action: 'mute', generation: null }],
        ['speaker', { action: 'simulate', text: 'Frase sintética', speaker: bad }, { action: 'simulate', text: 'Frase sintética' }],
        ['request_id', { action: 'retry_minutes', request_id: bad }, { action: 'retry_minutes', request_id: '!' }],
    ]) {
        const got = await call('POST', actions, { generation: a.generation, ...badBody });
        assert.ok(await alive(child), `worker survives action with bad ${label}`);
        assert.equal(got, await call('POST', actions, { generation: a.generation, ...reference }), `action with bad ${label} keeps the contract`);
    }
    for (const m of [a, b]) {
        assert.equal(await call('GET', `/api/meetings/${m.uuid}?generation=${m.generation}`), 200, `meeting ${m.uuid} still served`);
        assert.equal(await call('POST', `/api/meetings/${m.uuid}/actions`, { generation: m.generation, action: 'unmute' }), 200, `meeting ${m.uuid} still accepts actions`);
    }
    assert.equal(await call('POST', '/api/meetings', valid), 201, 'a valid create after the invalid ones succeeds');
});

test('non-finite or out-of-range Recall timestamps never move the meeting clock or the transcript times', async (t) => {
    const platform = await fakePlatform();
    const w = await startWorker();
    t.after(async () => { await w.worker.close(); await platform.close(); });
    const [ua, ub] = [uuidFor(664), uuidFor(665)];
    for (const u of [ua, ub]) assert.equal((await w.api('POST', '/api/meetings', createBody(u, platform))).status, 201);
    const a = w.worker.byUuid(ua), b = w.worker.byUuid(ub);
    const ws = await openRecallSocket(t, `${w.wsBase}/ws/recall?sid=${a.sid}&generation=${a.meta.generation}`, { headers: signedRecallHeaders() });
    // Raw text on purpose: JSON.stringify(Infinity) would send null and test nothing.
    const frame = (event, inner) => `{"event":"${event}","data":{"bot":{"id":"${a.meta.botId}"},"data":${inner}}}`;
    const who = '"participant":{"id":9,"name":"Participante sintético"}';
    const word = (text, s, e) => `{"text":"${text}","start_timestamp":{"relative":${s}},"end_timestamp":{"relative":${e}}}`;
    for (const rel of ['1e400', '-1e400', '1e300', '-5', '"7"']) {
        ws.send(frame('unknown', `{"timestamp":{"relative":${rel}}}`));
        ws.send(frame('participant_events.speech_on', `{${who},"timestamp":{"relative":${rel}}}`));
        ws.send(frame('participant_events.speech_off', `{${who},"timestamp":{"relative":${rel}}}`));
        ws.send(frame('transcript.data', `{${who},"words":[${word('fora-do-limite', rel, rel)}]}`));
    }
    // Wrong structures: no event name, non-string participant name, words not an array.
    ws.send(`{"data":{"bot":{"id":"${a.meta.botId}"},"data":{"timestamp":{"relative":5}}}}`);
    ws.send(frame('participant_events.join', '{"participant":{"id":10,"name":{"x":1}}}'));
    ws.send(frame('transcript.data', '{"participant":{"id":10,"name":["n"]},"words":{"text":"objeto"}}'));
    ws.send(frame('participant_events.chat_message', `{${who},"data":{"text":{"x":1}}}`));
    ws.send(frame('audio_mixed_raw.data', '{"buffer":{"x":1}}'));
    ws.send(frame('audio_mixed_raw.data', `{"timestamp":{"relative":1e400},"buffer":"${Buffer.concat([MARKER, Buffer.from('frase de audio sintetica')]).toString('base64')}"}`));
    ws.send(frame('transcript.data', `{${who},"words":[${word('valido', 2, 3)}]}`));
    const recall = () => lib.store.readJsonl(a.sid, 'recall.jsonl');
    const live = () => lib.store.readJsonl(a.sid, 'live.jsonl');
    await waitFor(() => recall().some((l) => l.text === 'valido'), { what: 'valid realtime transcript' });
    await waitFor(() => live().some((l) => l.text === 'frase de audio sintetica'), { what: 'audio utterance' });
    assert.equal((await w.api('POST', `/api/meetings/${ua}/actions`, { action: 'simulate', text: 'fala simulada', speaker: 'Participante sintético' })).status, 200);

    assert.equal(a.lastRel, 0, 'rejected timestamps leave the meeting clock untouched');
    assert.ok(a.checkpoints.every(([, rel]) => Number.isFinite(rel)), 'no non-finite audio checkpoint');
    assert.ok([...a.open.values()].every((rel) => rel == null), 'no speech interval opened with a rejected time');
    assert.deepEqual(a.intervals, []);
    assert.ok([...a.participants.values()].every((n) => typeof n === 'string'), 'only string participant names are kept');
    assert.ok(!recall().some((l) => l.text === 'objeto'), 'words that are not an array are ignored');
    assert.ok(lib.store.readJsonl(a.sid, 'chat.jsonl').every((l) => l.text === null || typeof l.text === 'string'), 'chat text is stored only as a string');
    for (const l of recall().filter((x) => x.text === 'fora-do-limite')) assert.deepEqual([l.rel, l.end], [null, null]);
    assert.deepEqual(recall().filter((l) => l.text === 'valido').map((l) => [l.rel, l.end]), [[2, 3]]);
    for (const l of live()) assert.ok(Number.isFinite(l.rel) && Number.isFinite(l.end), `live line «${l.text}» keeps finite times`);
    assert.equal(b.lastRel, 0, 'the other meeting is untouched');
    assert.deepEqual(lib.store.readJsonl(b.sid, 'recall.jsonl'), []);
});
