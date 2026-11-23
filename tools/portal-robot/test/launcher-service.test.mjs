// LF-100699: the launcher service is the only holder of the Docker socket. These
// tests run it with a fake `docker` (every call recorded, nothing executed) and
// check that whoever reaches it can only start the same locked-down session
// browser, by name, with a valid signature.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import http from 'node:http';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { after, before, beforeEach, describe, test } from 'node:test';
import { RemoteDockerLauncher, SESSION_LABEL, dockerRunArgs } from '../lib/stream/launcher.mjs';
import { startLauncherService } from '../lib/stream/launcher-service.mjs';
import { startStreamServer } from '../lib/stream/server.mjs';
import { SIGNATURE_HEADER, launcherKey, signRequest } from '../lib/stream/sign.mjs';

const SECRET = 's'.repeat(40);
const KEY = launcherKey(SECRET);
const CONFIG = { image: 'reg.example/lf-portal-session:dev-abc', network: 'lf-portal-sessions', proxyUrl: 'http://portal-egress:3128', memory: '768m', maxSeconds: 1200 };

let calls = [];
let fake = {};
const run = async (cmd, args) => {
    calls.push([cmd, ...args]);
    if (fake.fail) throw new Error('docker is down');
    if (args[0] === 'run') fake.onRun?.();
    if (args[0] === 'run' && fake.failRun) throw new Error('docker run timed out');
    if (args[0] === 'rm' && fake.failRm > 0) {
        fake.failRm -= 1;
        throw new Error('docker rm failed');
    }
    if (args[0] === 'rm') {
        fake.ps = '';
        return { stdout: '' };
    }
    if ((args[0] === 'image' || args[0] === 'network') && args[1] === 'inspect') {
        if (fake.healthFail) throw new Error('no such object');
        return { stdout: '[]' };
    }
    if (args[0] === 'inspect') return { stdout: fake.ip ?? '' };
    if (args[0] === 'ps') {
        // three different questions: the reap listing, one container by name, the live count
        if (args.includes('--format')) return { stdout: fake.ps ?? '' };
        if (args.some((a) => String(a).startsWith('name='))) return { stdout: fake.ps ?? '' };
        return { stdout: fake.live ?? '' };
    }
    return { stdout: '' };
};

let svc;
before(async () => { svc = await startLauncherService({ key: KEY, ...CONFIG, run, log: () => {} }); });
after(() => svc.close());
beforeEach(() => { calls = []; fake = {}; });

async function call(method, path, payload, { key = KEY, header } = {}) {
    const body = payload === undefined ? '' : (typeof payload === 'string' ? payload : JSON.stringify(payload));
    const r = await fetch(`${svc.url}${path}`, {
        method,
        headers: { 'content-type': 'application/json', [SIGNATURE_HEADER]: header ?? signRequest(key, method, path, body) },
        body: body === '' ? undefined : body,
    });
    const text = await r.text();
    return { status: r.status, body: text ? JSON.parse(text) : null };
}

describe('LF-100699: the launcher service', () => {
    test('healthz answers without a signature, and only when Docker, the session image and the network are there', async () => {
        const fresh = await startLauncherService({ key: KEY, ...CONFIG, run, log: () => {} });
        try {
            const r = await fetch(`${fresh.url}/healthz`);
            assert.equal(r.status, 200);
            assert.deepEqual(await r.json(), { ok: true });
            assert.ok(calls.some((c) => c[1] === 'image' && c[3] === CONFIG.image), 'the session image is checked');
            assert.ok(calls.some((c) => c[1] === 'network' && c[3] === CONFIG.network), 'the session network is checked');
        } finally {
            await fresh.close();
        }
        // review of #PR1: a launcher without the socket, the image or the network must not look healthy
        fake.healthFail = true;
        const broken = await startLauncherService({ key: KEY, ...CONFIG, run, log: () => {} });
        try {
            const r = await fetch(`${broken.url}/healthz`);
            assert.equal(r.status, 503);
            assert.deepEqual(await r.json(), { ok: false });
        } finally {
            await broken.close();
        }
    });

    test('healthz checks Docker at most every few seconds (it is reachable from the public /healthz)', async () => {
        const fresh = await startLauncherService({ key: KEY, ...CONFIG, run, log: () => {} });
        try {
            for (let i = 0; i < 5; i++) assert.equal((await fetch(`${fresh.url}/healthz`)).status, 200);
            assert.equal(calls.filter((c) => c[1] === 'image').length, 1);
        } finally {
            await fresh.close();
        }
    });

    test('no more live session containers than the cap, whoever asks', async () => {
        // a compromised portal-stream holds the key: the launcher itself must stop it from filling the host's memory
        fake.live = 'aaaaaaaaaaaa\nbbbbbbbbbbbb\ncccccccccccc\n';
        const r = await call('POST', '/sessions', { name: 'lf1560-session-abc', instance: 'stream-1' });
        assert.equal(r.status, 429);
        assert.ok(!calls.some((c) => c[1] === 'run'), 'no docker run past the cap');
        // the name check, then the live count over every session container
        assert.ok(calls.some((c) => c.join(' ') === `docker ps -q --filter label=${SESSION_LABEL}`));
        fake.live = 'aaaaaaaaaaaa\nbbbbbbbbbbbb\n';
        assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-abc', instance: 'stream-1' })).status, 201);
    });

    test('nothing reaches docker without the launcher signature', async () => {
        for (const [method, path, payload] of [['POST', '/sessions', { name: 'lf1560-session-abc', instance: 'x' }], ['DELETE', '/sessions/lf1560-session-abc'], ['GET', '/sessions/lf1560-session-abc/ip'], ['POST', '/reap', { instance: 'x' }]]) {
            assert.equal((await call(method, path, payload, { header: '' })).status, 401, `${method} ${path} unsigned`);
            // the shared secret itself is not the launcher key: a Laravel/stream signature is refused
            assert.equal((await call(method, path, payload, { key: SECRET })).status, 401, `${method} ${path} signed with the shared secret`);
            // a signature from 10 minutes ago (replay) is refused
            const body = payload === undefined ? '' : JSON.stringify(payload);
            const old = signRequest(KEY, method, path, body, Date.now() - 600_000);
            assert.equal((await call(method, path, payload, { header: old })).status, 401, `${method} ${path} old signature`);
        }
        assert.equal(calls.length, 0);
    });

    test('a session starts with the service own image, network and limits, whatever the request says', async () => {
        const r = await call('POST', '/sessions', { name: 'lf1560-session-abc123', instance: 'stream-1', image: 'alpine', network: 'host', privileged: true, volumes: ['/:/host'] });
        assert.equal(r.status, 201);
        assert.equal(calls.filter((c) => c[1] === 'run').length, 1);
        const [cmd, ...args] = calls.find((c) => c[1] === 'run');
        assert.equal(cmd, 'docker');
        assert.deepEqual(args, dockerRunArgs({ name: 'lf1560-session-abc123', ...CONFIG, cpus: '1', instance: 'stream-1' }));
        assert.ok(args.includes(CONFIG.image) && !args.includes('alpine'));
        assert.ok(!args.includes('--privileged') && !args.includes('-v') && !args.includes('--volume') && !args.includes('host'));
        assert.equal(args[args.indexOf('--network') + 1], CONFIG.network);
        assert.ok(args.includes('--cap-drop') && args.includes('--read-only'));
    });

    test('only session names and plain instance ids are accepted', async () => {
        for (const name of ['', 'x', 'lf1560-session-', 'lf1560-session-a/../../b', 'lf1560-session-a --privileged', 'other-container', `lf1560-session-${'a'.repeat(41)}`, 42, null]) {
            assert.equal((await call('POST', '/sessions', { name, instance: 'stream-1' })).status, 400, `name ${JSON.stringify(name)}`);
        }
        for (const instance of ['', 'a b', 'a;rm -rf', 'x'.repeat(64), 7]) {
            assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-abc', instance })).status, 400, `instance ${JSON.stringify(instance)}`);
        }
        assert.equal((await call('POST', '/sessions', '[1,2]')).status, 400);
        assert.equal((await call('POST', '/sessions', 'not json')).status, 400);
        assert.equal((await call('DELETE', '/sessions/app-wqf4')).status, 400);
        assert.equal((await call('GET', '/sessions/..%2f..%2fetc/ip')).status, 400);
        assert.equal(calls.length, 0);
    });

    test('remove deletes only a labelled session container with exactly that name', async () => {
        fake.ps = 'a1b2c3d4e5f6\n';
        assert.equal((await call('DELETE', '/sessions/lf1560-session-abc')).status, 204);
        assert.deepEqual(calls[0], ['docker', 'ps', '-aq', '--filter', `label=${SESSION_LABEL}`, '--filter', 'name=^/lf1560-session-abc$']);
        assert.deepEqual(calls[1], ['docker', 'rm', '-fv', 'a1b2c3d4e5f6']);
        calls = [];
        fake.ps = '';
        assert.equal((await call('DELETE', '/sessions/lf1560-session-gone')).status, 204);
        assert.equal(calls.length, 1, 'no rm when no labelled container has that name');
    });

    test('the address comes from the session network only', async () => {
        fake.ip = '172.30.0.7\n';
        const r = await call('GET', '/sessions/lf1560-session-abc/ip');
        assert.deepEqual(r, { status: 200, body: { ip: '172.30.0.7' } });
        assert.ok(calls[0].join(' ').includes(`index .NetworkSettings.Networks "${CONFIG.network}"`));
        fake.ip = 'garbage';
        assert.deepEqual((await call('GET', '/sessions/lf1560-session-abc/ip')).body, { ip: null });
    });

    test('reap removes this instance leftovers and stuck containers, not another instance live ones', async () => {
        const now = new Date();
        const fmt = (d) => d.toISOString().replace('T', ' ').slice(0, 19) + ' +0000 UTC';
        fake.ps = [
            `aaaaaaaaaaaa\tstream-1\t${fmt(now)}`,
            `bbbbbbbbbbbb\tstream-2\t${fmt(now)}`,
            `cccccccccccc\tstream-2\t${fmt(new Date(now - 3 * 3600_000))}`,
        ].join('\n');
        const r = await call('POST', '/reap', { instance: 'stream-1' });
        assert.deepEqual(r, { status: 200, body: { count: 2 } });
        assert.deepEqual(calls.at(-1), ['docker', 'rm', '-fv', 'aaaaaaaaaaaa', 'cccccccccccc']);
    });

    test('a docker failure is a 500 for that request, the service stays up', async () => {
        fake.fail = true;
        assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-abc', instance: 'stream-1' })).status, 500);
        fake.fail = false;
        assert.equal((await fetch(`${svc.url}/healthz`)).status, 200);
        assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-abc', instance: 'stream-1' })).status, 201);
    });

    test('an oversized body is refused, the service stays up', async () => {
        const r = await call('POST', '/sessions', { name: 'lf1560-session-abc', instance: 'stream-1', pad: 'x'.repeat(5000) }).catch(() => ({ status: 'reset' }));
        assert.ok(r.status === 500 || r.status === 'reset', `got ${r.status}`);
        assert.equal((await fetch(`${svc.url}/healthz`)).status, 200);
        assert.equal(calls.length, 0);
    });

    test('validation of #975 (1): reap leaves this instance\'s containers created after the given start time', async () => {
        const now = Date.now();
        const fmt = (d) => new Date(d).toISOString().replace('T', ' ').slice(0, 19) + ' +0000 UTC';
        fake.ps = [
            `aaaaaaaaaaaa\tstream-1\t${fmt(now - 120_000)}`, // a leftover of this instance's previous run
            `dddddddddddd\tstream-1\t${fmt(now)}`, // a session this running process has just opened
        ].join('\n');
        const r = await call('POST', '/reap', { instance: 'stream-1', before: now - 60_000 });
        assert.deepEqual(r, { status: 200, body: { count: 1 } });
        assert.deepEqual(calls.at(-1), ['docker', 'rm', '-fv', 'aaaaaaaaaaaa']);
        assert.equal((await call('POST', '/reap', { instance: 'stream-1', before: 'yesterday' })).status, 400);
    });

    test('validation of #975 (2): parallel starts never pass the cap', async () => {
        let live = 0;
        const slowRun = async (cmd, args) => {
            if (args[0] === 'ps' && !args.some((a) => String(a).startsWith('name='))) return { stdout: Array.from({ length: live }, (_, i) => `abc${i}def0123`).join('\n') };
            if (args[0] === 'ps') return { stdout: '' };
            if (args[0] === 'run') {
                await new Promise((r) => setTimeout(r, 100));
                live += 1;
            }
            return { stdout: '' };
        };
        const capped = await startLauncherService({ key: KEY, ...CONFIG, maxSessions: 3, run: slowRun, log: () => {} });
        try {
            const statuses = await Promise.all(Array.from({ length: 10 }, (_, i) => {
                const body = JSON.stringify({ name: `lf1560-session-p${i}`, instance: 'stream-1' });
                return fetch(`${capped.url}/sessions`, { method: 'POST', headers: { [SIGNATURE_HEADER]: signRequest(KEY, 'POST', '/sessions', body) }, body }).then((r) => r.status);
            }));
            assert.equal(statuses.filter((s) => s === 201).length, 3);
            assert.equal(statuses.filter((s) => s === 429).length, 7);
            assert.equal(live, 3);
        } finally {
            await capped.close();
        }
    });

    test('validation of #975 (3): a failed docker run is cleaned up by the launcher itself', async () => {
        fake.failRun = true;
        fake.onRun = () => { fake.ps = 'deadbeef0004\n'; };
        assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-slow', instance: 'stream-1' })).status, 500);
        assert.deepEqual(calls.filter((c) => c[1] === 'rm'), [['docker', 'rm', '-fv', 'deadbeef0004']]);
    });

    test('validation of #975 (3): a name that already exists is a 409 — no docker run, nothing removed', async () => {
        fake.ps = 'cafecafe0001\n';
        assert.equal((await call('POST', '/sessions', { name: 'lf1560-session-taken', instance: 'stream-1' })).status, 409);
        assert.ok(!calls.some((c) => c[1] === 'run' || c[1] === 'rm'));
    });

    test('validation of #975 (4): concurrent healthz share one Docker check', async () => {
        let inspects = 0;
        const slow = async (cmd, args) => {
            if (args[0] === 'image') {
                inspects += 1;
                await new Promise((r) => setTimeout(r, 200));
            }
            return { stdout: '[]' };
        };
        const fresh = await startLauncherService({ key: KEY, ...CONFIG, run: slow, log: () => {} });
        try {
            const codes = await Promise.all(Array.from({ length: 20 }, () => fetch(`${fresh.url}/healthz`).then((r) => r.status)));
            assert.ok(codes.every((c) => c === 200));
            assert.equal(inspects, 1);
        } finally {
            await fresh.close();
        }
    });
});

describe('LF-100699: the stream side (RemoteDockerLauncher)', () => {
    test('launch asks the launcher, connects to the session browser, and kill removes it', async () => {
        // a stand-in for the session browser DevTools endpoint
        const cdp = http.createServer((req, res) => {
            res.writeHead(200, { 'content-type': 'application/json' });
            res.end(JSON.stringify({ webSocketDebuggerUrl: 'ws://127.0.0.1:9222/devtools/browser/xyz' }));
        });
        await new Promise((r) => cdp.listen(0, '127.0.0.1', r));
        try {
            fake.ip = '127.0.0.1';
            const launcher = new RemoteDockerLauncher({ url: svc.url, key: KEY, instance: 'stream-1', cdpPort: cdp.address().port });
            const h = await launcher.launch('0b0c3a52-1111-4222-8333-944445555666');
            assert.equal(h.container, 'lf1560-session-0b0c3a52111142228333944445555666');
            assert.equal(h.cdp, `ws://127.0.0.1:${cdp.address().port}/devtools/browser/xyz`);
            // the name check, the live-session count (the cap), then the container itself
            assert.deepEqual(calls.slice(0, 3).map((c) => c.slice(1, 3).join(' ')), ['ps -aq', 'ps -q', `run -d`]);
            fake.ps = 'deadbeef0001\n';
            await h.kill();
            await h.kill(); // idempotent
            assert.deepEqual(calls.filter((c) => c[1] === 'rm'), [['docker', 'rm', '-fv', 'deadbeef0001']]);
            fake.ps = '';
            assert.equal(await launcher.reap(), 0);
            assert.equal(await launcher.healthy(), true);
        } finally {
            await new Promise((r) => cdp.close(r));
        }
    });

    test('a launch that fails after docker run asks the launcher to remove the container', async () => {
        // review of #PR1: `docker run -d` can create the container and still time out
        fake.failRun = true;
        fake.onRun = () => { fake.ps = 'deadbeef0002\n'; };
        const launcher = new RemoteDockerLauncher({ url: svc.url, key: KEY, instance: 'stream-1' });
        await assert.rejects(launcher.launch('abc'), /launcher refused the session \(500\)/);
        assert.deepEqual(calls.filter((c) => c[1] === 'rm'), [['docker', 'rm', '-fv', 'deadbeef0002']]);
    });

    test('kill retries when the launcher cannot remove the container yet', async () => {
        const cdp = http.createServer((req, res) => {
            res.writeHead(200, { 'content-type': 'application/json' });
            res.end(JSON.stringify({ webSocketDebuggerUrl: 'ws://127.0.0.1:9222/devtools/browser/xyz' }));
        });
        await new Promise((r) => cdp.listen(0, '127.0.0.1', r));
        try {
            fake.ip = '127.0.0.1';
            const launcher = new RemoteDockerLauncher({ url: svc.url, key: KEY, instance: 'stream-1', cdpPort: cdp.address().port, retryMs: 20 });
            const h = await launcher.launch('abc');
            fake.ps = 'deadbeef0003\n';
            fake.failRm = 2;
            await h.kill();
            assert.equal(calls.filter((c) => c[1] === 'rm').length, 3, 'two failures, then removed');
        } finally {
            await new Promise((r) => cdp.close(r));
        }
    });

    test('a launcher refusal fails the launch', async () => {
        const launcher = new RemoteDockerLauncher({ url: svc.url, key: SECRET, instance: 'stream-1' });
        await assert.rejects(launcher.launch('abc'), /launcher refused the session \(401\)/);
        assert.equal(calls.length, 0);
    });

    test('an unreachable launcher reports unhealthy', async () => {
        assert.equal(await new RemoteDockerLauncher({ url: 'http://127.0.0.1:9', key: KEY }).healthy(), false);
    });

    test('the stream /healthz asks the launcher at most every few seconds', async () => {
        let asked = 0;
        const launcher = { launch: async () => { throw new Error('no'); }, healthy: async () => { asked += 1; return true; } };
        const s = await startStreamServer({ secret: SECRET, callbackBase: 'http://127.0.0.1:9', launcher, log: () => {} });
        try {
            for (let i = 0; i < 5; i++) assert.equal((await (await fetch(`${s.url}/healthz`)).json()).launcher, 'up');
            assert.equal(asked, 1);
        } finally {
            await s.close();
        }
    });

    test('validation of #975 (1): the remote reap sends this process start time', async () => {
        const started = Date.now() - 5_000;
        const now = Date.now();
        const fmt = (d) => new Date(d).toISOString().replace('T', ' ').slice(0, 19) + ' +0000 UTC';
        fake.ps = `dddddddddddd\tstream-1\t${fmt(now)}`; // opened by this process after it started
        const launcher = new RemoteDockerLauncher({ url: svc.url, key: KEY, instance: 'stream-1', startedAt: started });
        assert.equal(await launcher.reap(), 0);
        assert.ok(!calls.some((c) => c[1] === 'rm'), 'the live session is not removed');
    });

    test('validation of #975 (4): concurrent public healthz share one launcher check', async () => {
        let asked = 0;
        const launcher = { launch: async () => { throw new Error('no'); }, healthy: async () => { asked += 1; await new Promise((r) => setTimeout(r, 200)); return true; } };
        const s = await startStreamServer({ secret: SECRET, callbackBase: 'http://127.0.0.1:9', launcher, log: () => {} });
        try {
            const bodies = await Promise.all(Array.from({ length: 20 }, () => fetch(`${s.url}/healthz`).then((r) => r.json())));
            assert.ok(bodies.every((b) => b.launcher === 'up'));
            assert.equal(asked, 1);
        } finally {
            await s.close();
        }
    });

    test('LF-100614/LF-100726: the stream /healthz reports a fingerprint of the version it runs, never the tag', async () => {
        const launcher = { launch: async () => { throw new Error('no'); } };
        const s = await startStreamServer({ secret: SECRET, callbackBase: 'http://127.0.0.1:9', launcher, version: 'prod-abc', log: () => {} });
        try {
            const body = await (await fetch(`${s.url}/healthz`)).json();
            // the same test vector as deploy/tests/test_wait_portal_idle.py
            assert.deepEqual(body, { ok: true, sessions: 0, version: 'b-5b63b4260349e916' });
            assert.ok(!JSON.stringify(body).includes('prod-abc'));
        } finally {
            await s.close();
        }
    });

    test('the stream /healthz reports the launcher, and only when there is one to report', async () => {
        for (const [launcher, expected] of [
            [{ launch: async () => { throw new Error('no'); }, healthy: async () => true }, { ok: true, sessions: 0, launcher: 'up' }],
            [{ launch: async () => { throw new Error('no'); }, healthy: async () => false }, { ok: true, sessions: 0, launcher: 'down' }],
            [{ launch: async () => { throw new Error('no'); } }, { ok: true, sessions: 0 }],
        ]) {
            const s = await startStreamServer({ secret: SECRET, callbackBase: 'http://127.0.0.1:9', launcher, log: () => {} });
            try {
                assert.deepEqual(await (await fetch(`${s.url}/healthz`)).json(), expected);
            } finally {
                await s.close();
            }
        }
    });
});

describe('LF-100699: the stream service starts even when the launcher hangs', () => {
    test('serve.mjs answers /healthz at once; the startup clean-up runs in the background', { timeout: 30_000 }, async () => {
        // a launcher that accepts connections and never answers
        const held = new Set();
        const hang = net.createServer((sock) => { held.add(sock); sock.on('error', () => {}); });
        await new Promise((r) => hang.listen(0, '127.0.0.1', r));
        const free = net.createServer();
        await new Promise((r) => free.listen(0, '127.0.0.1', r));
        const port = free.address().port;
        await new Promise((r) => free.close(r));
        const serve = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'serve.mjs');
        const child = spawn(process.execPath, [serve], {
            stdio: ['ignore', 'ignore', 'pipe'],
            env: {
                ...process.env,
                PORTAL_STREAM_SECRET: SECRET,
                PORTAL_STREAM_CALLBACK_URL: 'http://127.0.0.1:9',
                PORTAL_STREAM_ALLOWED_ORIGIN: 'https://lf.example',
                PORTAL_STREAM_LAUNCHER: 'remote',
                PORTAL_LAUNCHER_URL: `http://127.0.0.1:${hang.address().port}`,
                PORTAL_STREAM_HOST: '127.0.0.1',
                PORTAL_STREAM_PORT: String(port),
            },
        });
        try {
            const t0 = Date.now();
            let body = null;
            while (Date.now() - t0 < 8_000 && !body) {
                try {
                    body = await (await fetch(`http://127.0.0.1:${port}/healthz`)).json();
                } catch {
                    await new Promise((r) => setTimeout(r, 200));
                }
            }
            assert.ok(body, 'the stream answered /healthz within 8 s while the launcher hangs');
            assert.equal(body.ok, true);
            assert.equal(body.launcher, 'down');
        } finally {
            child.kill('SIGKILL');
            for (const sock of held) sock.destroy();
            await new Promise((r) => hang.close(r));
        }
    });
});
