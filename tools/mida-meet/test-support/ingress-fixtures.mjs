// Dedicated synthetic process. Never imported by server.js/start:local/defaultDeps.
import './offline-guard.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import { once } from 'node:events';
import { fileURLToPath } from 'node:url';
import { syntheticGlb, syntheticPng } from './synthetic-assets.mjs';

console.log = () => {}; console.error = () => {};
let worker, callbacks, closed = false, dispatches = 0, stage = 'fixture-configuration';
const stop = async () => {
    if (closed) return;
    closed = true;
    await worker?.close();
    if (callbacks) { callbacks.closeAllConnections(); await new Promise(resolve => callbacks.close(resolve)); }
    process.send?.({ type: 'closed' });
    process.exit(0);
};
try {
    const host = process.env.MIDA_INGRESS_FIXTURE_HOST;
    if (!/^[a-z0-9-]+\.trycloudflare\.com$/.test(host || '')) throw Error();
    const h = await import('./harness.mjs');
    const cfg = h.lib.config.config;
    const root = fileURLToPath(new URL('../../../',import.meta.url));
    const run = process.env.MIDA_INGRESS_RUN_DIR;
    const runsRoot = path.join(root,'.local-validation/pilot-ingress/runs');
    if (!run || path.dirname(run) !== runsRoot || !/^[a-f0-9-]{36}$/.test(path.basename(run))) throw Error();
    Object.assign(cfg, { allowHttp: false, allowUnsignedRecall: false, legacyAdmin: false, invites: false,
        publicUrl: `https://${host}`, callbackOrigins: [`https://${host}`], mediaHosts: [],
        dataDir:path.join(run,'synthetic-worker'),assetsDir:path.join(run,'synthetic-assets') });
    const { inventoryAssets } = await import('../lib/assets.js');
    fs.mkdirSync(cfg.assetsDir, { recursive: true });
    fs.writeFileSync(path.join(cfg.assetsDir, 'mida.glb'), syntheticGlb());
    fs.writeFileSync(path.join(cfg.assetsDir, 'mida-fallback.png'), syntheticPng());
    const threeRoot = fileURLToPath(new URL('../node_modules/three', import.meta.url));
    fs.writeFileSync(path.join(cfg.assetsDir, 'manifest.json'), JSON.stringify(inventoryAssets(cfg.assetsDir, threeRoot)));
    // All provider operations stay in this offline fixture; no LF authority
    // adapter is injected. Controlled creates must still return the real 423.
    const deps = h.fakeDeps({ fetchCallback: async () => new Response('{}', { status: 200 }) });
    worker = h.lib.app.createWorker({ deps });
    const port = await worker.listen(8442, '127.0.0.1');
    const api = async (body, token = h.WORKER_TOKEN) => {
        const res = await fetch(`http://127.0.0.1:${port}/api/meetings`, { method: 'POST',
            headers: { 'content-type': 'application/json', authorization: `Bearer ${token}` }, body: JSON.stringify(body) });
        return { status: res.status, body: await res.json() };
    };
    const uuid = h.uuidFor(88001), generation = h.generationForUuid(uuid);
    const callbackToken = 'synthetic-ingress-callback-not-a-real-secret';
    const body = h.createBody(uuid, { callbackUrl: () => `https://${host}/api/mida-meet/${uuid}` }, { callback_token: callbackToken });
    stage = 'fixture-bearer';
    assert.equal((await api(body, 'wrong')).status, 401);
    stage = 'fixture-423';
    const denied = await api({ ...body, uuid: h.uuidFor(88002), capture_mode: 'controlled' });
    assert.equal(denied.status, 423); assert.equal(denied.body.error_code, 'provider_pre_capture_unverified');
    assert.equal(deps.recall.calls.create.length, 0);
    stage = 'fixture-synthetic-session';
    assert.equal((await api(body)).status, 201);
    const meeting = worker.byUuid(uuid);
    const handler = meeting.onRecallEvent.bind(meeting);
    meeting.onRecallEvent = message => { dispatches++; return handler(message); };
    const deliveries = new Set();
    callbacks = http.createServer(async (req, res) => {
        res.setHeader('Cache-Control','no-store');
        let text = '';
        for await (const chunk of req) { text += chunk; if (text.length > 65536) { res.writeHead(413).end(); return; } }
        if (req.headers.authorization !== `Bearer ${callbackToken}`) { res.writeHead(401).end('{}'); return; }
        const url = new URL(req.url, `https://${host}`);
        if (!new RegExp(`^/api/mida-meet/${uuid}/(events|state|minutes)$`).test(url.pathname)
            || url.searchParams.get('generation') !== generation) { res.writeHead(409).end('{}'); return; }
        let payload;
        try { payload = JSON.parse(text); } catch { res.writeHead(422).end('{}'); return; }
        if (payload.uuid !== uuid || payload.generation !== generation || !req.headers['x-mida-meet-delivery']) { res.writeHead(409).end('{}'); return; }
        if (req.headers['x-forwarded-proto'] !== 'https') { res.writeHead(400).end('{}'); return; }
        const id = req.headers['x-mida-meet-delivery'];
        if (deliveries.has(id)) { res.writeHead(409).end('{}'); return; }
        deliveries.add(id); res.writeHead(200).end('{}');
    });
    callbacks.listen(8444,'127.0.0.1'); await once(callbacks,'listening');
    process.send?.({ type:'ready', descriptor: { uuid, generation, sid:meeting.sid, botId:meeting.meta.botId,
        avatarToken:meeting.meta.avatarToken, callbackToken, workerToken:h.WORKER_TOKEN, webhookSecret:h.WEBHOOK_SECRET,
        controlledStatus:423, providerMode:'OFFLINE_FIXTURES' } });
    process.on('message', message => {
        if (message?.type === 'stop') stop();
        if (message?.type === 'stats') process.send?.({ type:'stats', dispatches, starts:deps.recall.calls.start.length,
            creates:deps.recall.calls.create.length, callbacks:deliveries.size });
    });
    process.on('SIGINT',stop); process.on('SIGTERM',stop); process.on('disconnect',stop);
} catch(error) { process.send?.({ type:'failed', stage, diagnostic:error?.name }); await stop(); }
