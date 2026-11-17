// Explicit offline qualification; never starts cloudflared or loads .env.
import '../test-support/offline-guard.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { fileURLToPath } from 'node:url';
import WebSocket from 'ws';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const host = 'mida-pilot.example.invalid';
let stage = 'arguments';
const results = [];
const passed = name => results.push(name);
const close = async server => {
    if (!server) return;
    server.closeAllConnections?.();
    await new Promise(resolve => server.close(resolve));
};
const listen = async server => {
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    return server.address().port;
};
function command(bin, args) {
    return new Promise((resolve, reject) => {
        const proc = spawn(bin, args, { windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
        const timer = setTimeout(() => { proc.kill(); reject(Error('command timeout')); }, 10000);
        let stdout = '';
        proc.stdout.on('data', chunk => { stdout += chunk; });
        proc.stderr.resume();
        proc.on('error', () => { clearTimeout(timer); reject(Error('command failed')); });
        proc.on('close', code => { clearTimeout(timer); code ? reject(Error('command failed')) : resolve(stdout); });
    });
}
function request(port, pathname, { method = 'GET', headers = {}, body } = {}) {
    return new Promise((resolve, reject) => {
        const req = http.request({ hostname: '127.0.0.1', port, path: pathname, method,
            headers: { host, 'content-type': 'application/json', ...headers } }, res => {
            let text = '';
            res.on('data', chunk => { text += chunk; });
            res.on('end', () => resolve({ status: res.statusCode, text, headers: res.headers }));
        });
        req.setTimeout(5000, () => req.destroy(Error('request timeout')));
        req.on('error', reject);
        req.end(body);
    });
}
function websocket(port, pathname, headers = {}) {
    return new Promise((resolve, reject) => {
        const ws = new WebSocket(`ws://127.0.0.1:${port}${pathname}`, { headers: { host, ...headers }, handshakeTimeout: 5000 });
        const timer = setTimeout(() => { ws.terminate(); reject(Error('WS timeout')); }, 6000);
        ws.on('error', () => {});
        ws.once('unexpected-response', (_req, res) => { clearTimeout(timer); res.resume(); ws.terminate(); resolve(res.statusCode); });
        ws.once('open', () => { clearTimeout(timer); ws.terminate(); resolve(101); });
    });
}

async function main() {
    assert.equal(process.argv.length, 4);
    assert.equal(process.argv[2], '--caddy');
    const caddy = path.resolve(process.argv[3]);
    assert.ok(fs.existsSync(caddy));
    const h = await import('../test-support/harness.mjs');
    h.lib.config.config.allowUnsignedRecall = false;
    const log = console.log;
    console.log = () => {}; // Synthetic runtime output stays private too.
    let worker, platform, callbacks, proxy, reserve, exited;
    try {
        // Callback routing is exercised separately below; keep background fixture
        // outbox delivery in-memory so it cannot race listener shutdown.
        const deps = h.fakeDeps({ fetchCallback: async () => new Response('{"ok":true}', { status: 200 }) });
        worker = h.lib.app.createWorker({ deps });
        const workerPort = await worker.listen(0, '127.0.0.1');
        platform = await h.fakePlatform();
        const received = [];
        callbacks = http.createServer(async (req, res) => {
            let body = '';
            for await (const chunk of req) body += chunk;
            received.push({ url: req.url, headers: req.headers, body });
            res.writeHead(req.headers.authorization === 'Bearer synthetic-callback' ? 200 : 401).end('{}');
        });
        const callbackPort = await listen(callbacks);
        reserve = http.createServer();
        const proxyPort = await listen(reserve);
        await close(reserve); reserve = null;
        const template = path.join(root, 'tools/mida-meet/local-pilot/Caddyfile.example');
        const file = path.join(root, '.local-validation/ingress-offline.Caddyfile');
        fs.mkdirSync(path.dirname(file), { recursive: true });
        fs.writeFileSync(file, fs.readFileSync(template, 'utf8').replaceAll(':8443', `:${proxyPort}`)
            .replaceAll('127.0.0.1:8442', `127.0.0.1:${workerPort}`)
            .replaceAll('127.0.0.1:8444', `127.0.0.1:${callbackPort}`));
        stage = 'configuration';
        await command(caddy, ['validate', '--config', template, '--adapter', 'caddyfile']);
        const config = JSON.parse(await command(caddy, ['adapt', '--config', file, '--adapter', 'caddyfile']));
        assert.equal(config.admin.disabled, true);
        assert.equal(config.admin.config.persist, false);
        assert.deepEqual(config.apps.http.servers.srv0.listen, [`127.0.0.1:${proxyPort}`]);
        assert.equal(config.apps.http.servers.srv0.logs, undefined);
        assert.ok(config.logging.logs.default.exclude.includes('http.log.error'));
        passed('configuration_loopback_no_admin_no_request_logs');
        proxy = spawn(caddy, ['run', '--config', file, '--adapter', 'caddyfile'], { windowsHide: true, stdio: 'ignore' });
        let childFailed = false;
        proxy.on('error', () => { childFailed = true; });
        exited = new Promise(resolve => proxy.once('close', resolve));
        await h.waitFor(async () => {
            assert.equal(childFailed, false);
            try { return (await request(proxyPort, '/')).status === 404; } catch { return false; }
        }, { timeout: 5000 });
        stage = 'allowlist';
        for (const pathname of ['/', '/login', '/healthz', '/api/meetings', '/api/kb/reload', '/storage/x', '/.env', '/assets/private', '/static/index.html']) {
            assert.equal((await request(proxyPort, pathname)).status, 404);
        }
        assert.equal((await request(proxyPort, '/static/avatar.js', { headers: { host: 'unapproved.example.invalid' } })).status, 404);
        for (const method of ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS']) {
            assert.equal((await request(proxyPort, '/webhook/recall', { method })).status, 404);
        }
        assert.equal((await request(proxyPort, '/api/meetings', { method: 'POST', headers: { authorization: `Bearer ${h.WORKER_TOKEN}` }, body: '{}' })).status, 404);
        assert.equal((await request(proxyPort, '/api/mida-meet/------------------------------------/events', { method: 'POST' })).status, 404);
        assert.equal((await request(proxyPort, '/static/avatar.js')).status, 200);
        passed('hostname_method_path_admin_allowlist');
        stage = 'capture_hold';
        const api = body => request(workerPort, '/api/meetings', { method: 'POST', headers: { authorization: `Bearer ${h.WORKER_TOKEN}` }, body: JSON.stringify(body) });
        const denied = await api(h.createBody(h.uuidFor(99001), platform, { capture_mode: 'controlled' }));
        assert.equal(denied.status, 423);
        assert.equal(JSON.parse(denied.text).error_code, 'provider_pre_capture_unverified');
        assert.equal(deps.recall.calls.create.length, 0);
        assert.equal(deps.recall.calls.start.length, 0);
        passed('real_authority_absent_423_zero_provider_operations');
        // Only the harness enables syntheticOnly; no adapter is wired into start:local.
        const uuid = h.uuidFor(99002);
        assert.equal((await api(h.createBody(uuid, platform))).status, 201);
        const meeting = worker.byUuid(uuid), generation = meeting.meta.generation;
        assert.equal(deps.recall.calls.create[0].recording_config, null);
        const suffix = `?sid=${meeting.sid}&generation=${generation}`;
        const webhook = `/webhook/recall${suffix}`;
        const body = JSON.stringify({ event: 'fixture.noop', data: { bot: { id: meeting.meta.botId } } }, null, 2);
        const signed = h.signedRecallHeaders(body);
        const send = (content, headers = signed, pathname = webhook) => request(proxyPort, pathname, { method: 'POST', headers, body: content });
        stage = 'signed_webhooks';
        let dispatches = 0;
        const handler = meeting.onRecallEvent.bind(meeting);
        meeting.onRecallEvent = msg => { dispatches++; return handler(msg); };
        assert.equal((await send(body)).status, 200);
        assert.equal((await send(body)).status, 200);
        assert.equal(dispatches, 1);
        assert.equal((await send(body + ' ')).status, 401);
        assert.equal((await send(body, {})).status, 401);
        assert.equal((await send(body, h.signedRecallHeaders(body, { timestamp: Math.floor(Date.now() / 1000) - 301 }))).status, 401);
        assert.equal((await send(body, h.signedRecallHeaders(body), webhook.replace(generation, h.generationForUuid(h.uuidFor(99003))))).status, 400);
        const foreign = body.replace(meeting.meta.botId, 'foreign-fixture-bot');
        assert.equal((await send(foreign, h.signedRecallHeaders(foreign))).status, 400);
        assert.equal(dispatches, 1);
        passed('raw_body_hmac_timestamp_replay_generation_bot_binding');
        stage = 'callbacks';
        for (const type of ['events', 'state', 'minutes']) {
            const pathname = `/api/mida-meet/${uuid}/${type}?generation=${generation}`;
            assert.equal((await request(proxyPort, pathname, { method: 'POST', headers: { authorization: 'Bearer synthetic-callback', 'x-mida-meet-delivery': 'fixture-delivery' }, body })).status, 200);
            const rec = received.at(-1);
            assert.equal(rec.body, body);
            assert.equal(rec.url, pathname);
            assert.equal(rec.headers.authorization, 'Bearer synthetic-callback');
            assert.equal(rec.headers['x-forwarded-proto'], 'https');
            assert.equal(rec.headers['x-mida-meet-delivery'], 'fixture-delivery');
            assert.equal((await request(proxyPort, pathname, { method: 'POST', body })).status, 401);
            assert.equal((await request(proxyPort, pathname)).status, 404);
        }
        passed('callback_routes_bytes_bearer_delivery_generation_preserved_fake_target');
        stage = 'websockets';
        assert.equal(await websocket(proxyPort, `/ws/avatar?s=${meeting.sid}&t=${meeting.meta.avatarToken}`), 101);
        assert.equal(await websocket(proxyPort, `/ws/avatar?s=${meeting.sid}&t=invalid`), 401);
        const recallWs = `/ws/recall${suffix}`;
        const signedWs = h.signedRecallHeaders('');
        assert.equal(await websocket(proxyPort, recallWs, signedWs), 101);
        assert.equal(await websocket(proxyPort, recallWs, signedWs), 401);
        assert.equal(await websocket(proxyPort, recallWs), 401);
        assert.equal(await websocket(proxyPort, recallWs.replace(generation, h.generationForUuid(h.uuidFor(99003))), h.signedRecallHeaders('')), 401);
        assert.equal(await websocket(proxyPort, '/api/meetings'), 404);
        assert.equal(deps.recall.calls.start.length, 0);
        passed('websocket_upgrade_avatar_token_signed_recall_replay_generation');
        stage = 'sanitized_errors';
        await close(callbacks); callbacks = null;
        assert.equal((await request(proxyPort, `/api/mida-meet/${uuid}/events?t=synthetic-private`, { method: 'POST', body })).status, 502);
        passed('unavailable_upstream_502_error_request_logging_disabled');
    } finally {
        proxy?.kill();
        if (exited) await exited;
        await close(reserve);
        await close(callbacks);
        await worker?.close();
        await platform?.close();
        console.log = log;
    }
    fs.writeFileSync(path.join(root, '.local-validation/ingress-offline-result.json'), JSON.stringify({ result: 'PASS', groups: results, publicTLS: 'NOT_TESTED', realProviders: false }, null, 2));
    console.log(JSON.stringify({ result: 'PASS', groups: results.length, publicTLS: 'NOT_TESTED', realProviders: false }));
}
main().catch(() => { console.error(JSON.stringify({ result: 'FAIL', stage })); process.exitCode = 1; });
