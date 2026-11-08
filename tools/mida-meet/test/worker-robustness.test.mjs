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
import { lib, startWorker } from '../test-support/harness.mjs';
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

test('a recall websocket frame that is JSON null does not crash the worker', async (t) => {
    const child = await startChild(t);
    const ws = new WebSocket(`ws://127.0.0.1:${child.port}/ws/recall?sid=${new URL(child.avatarUrl).searchParams.get('s')}&generation=${child.generation}&token=${child.webhookSecret}`);
    await new Promise((r) => { ws.on('open', r); ws.on('error', r); ws.on('unexpected-response', r); });
    for (const frame of ['null', '1', '"x"']) if (ws.readyState === 1) ws.send(frame);
    assert.ok(await alive(child), 'worker process must stay alive and answer /healthz');
    ws.close();
});
