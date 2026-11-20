// LF-100390 — the HTTP + WebSocket side of the calls worker.
//   POST /acs/incoming?token=…            Event Grid: subscription handshake + IncomingCall
//   POST /acs/callbacks/<call>?token=…     Call Automation mid-call events (connected / disconnected)
//   WS   /media/<call>?token=…             ACS bidirectional audio for that call
//   GET  /healthz
// The Event Grid token is fixed (CALLS_WEBHOOK_TOKEN); each answered call gets its own random
// token for its callback and media URLs, so a leaked URL is good for one call only.
import http from 'node:http';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { WebSocketServer } from 'ws';
import { parseEventGrid, parseCallbacks } from './acs.js';
import { parseMediaMessage, Player } from './media.js';
import { maskNumber } from './guard.js';
import { CascadeCall } from './engines/cascade.js';
import { VoiceLiveCall } from './engines/voicelive.js';

const MAX_BODY = 64 * 1024;
const PENDING_TTL_MS = 60_000;

const sameToken = (a, b) => {
    const x = Buffer.from(String(a ?? ''));
    const y = Buffer.from(String(b ?? ''));
    return x.length === y.length && crypto.timingSafeEqual(x, y);
};

function readBody(req) {
    return new Promise((resolve, reject) => {
        let size = 0;
        const chunks = [];
        req.on('data', (c) => {
            size += c.length;
            if (size > MAX_BODY) {
                reject(Object.assign(new Error('too large'), { status: 413 }));
                req.destroy();
                return;
            }
            chunks.push(c);
        });
        req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
        req.on('error', reject);
    });
}

const json = (res, status, obj) => {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(JSON.stringify(obj));
};

export function createApp(deps) {
    const { cfg, acs, platform, speech, guard, openSocket } = deps;
    const now = deps.now ?? Date.now;
    const setTimer = deps.setTimer ?? setTimeout;
    const clearTimer = deps.clearTimer ?? clearTimeout;
    const log = deps.log ?? ((m) => console.log(`[mida-calls] ${new Date().toISOString()} ${m}`));
    const metricsFile = path.join(cfg.dataDir, 'metrics.jsonl');
    fs.mkdirSync(cfg.dataDir, { recursive: true });

    /** callId → { number, token, callConnectionId, createdAt, connectedAt, engine, ws, ended } */
    const calls = new Map();

    // Never the transcript, never the number: only timings and outcomes (latency table on the card).
    const metric = (callId, row) => {
        const line = { at: new Date(now()).toISOString(), engine: cfg.engine, call: callId, ...row };
        try { fs.appendFileSync(metricsFile, `${JSON.stringify(line)}\n`); } catch (e) { log(`metrics: ${e.message}`); }
    };

    const active = () => [...calls.values()].filter((c) => !c.ended).length;
    let stopping = false;

    function endCall(callId, why) {
        const c = calls.get(callId);
        if (!c || c.ended) return Promise.resolve();
        c.ended = true;
        clearTimer(c.expiry);
        clearTimer(c.flushTimer);
        c.engine?.close();
        try { c.ws?.close(); } catch { /* already closed */ }
        const seconds = c.connectedAt ? (now() - c.connectedAt) / 1000 : 0;
        const unrecorded = seconds - (c.recordedMs ?? 0) / 1000;
        if (unrecorded > 0) guard.record(unrecorded);
        metric(callId, { kind: 'call', seconds: Math.round(seconds), why });
        log(`call ${callId} ended (${why}, ${Math.round(seconds)} s)`);
        // t43 a2 MED-1: whenever WE end the call (media dropped, no media, shutdown, answer failed),
        // the ACS leg is hung up too, or the line stays open, keeps billing and the one-call rule breaks.
        let hung = Promise.resolve();
        if (why !== 'disconnected' && why !== 'hangup' && c.callConnectionId) {
            hung = Promise.resolve().then(() => acs.hangUp(c.callConnectionId)).catch((e) => log(`hangup ${callId} (${why}): ${e.message}`));
        }
        if (c.client?.callRef) {
            Promise.resolve().then(() => platform.end({ account: c.number, callRef: c.client.callRef })).catch((e) => log(`end ${callId}: ${e.message}`));
        }
        setTimer(() => calls.delete(callId), 5000);
        return hung;
    }

    async function hangUp(callId) {
        const c = calls.get(callId);
        if (c?.callConnectionId) {
            try { await acs.hangUp(c.callConnectionId); } catch (e) { log(`hangup ${callId}: ${e.message}`); }
        }
        endCall(callId, 'hangup');
    }

    async function onIncoming(ev) {
        const verdict = guard.admit(ev.from, ev.fromKind, { clients: cfg.clientsEnabled });
        // LF-101089: up to CALLS_MAX_CONCURRENT calls at once; the next one hears busy.
        if (verdict.ok && (stopping || active() >= cfg.maxConcurrent)) Object.assign(verdict, { ok: false, reason: 'busy' });
        if (verdict.ok && verdict.kind === 'client') {
            // Before answering: the platform opens the call (its own ref, bound to this number).
            // A platform that is off or unreachable means the call is not answered, as before.
            try {
                const l = await platform.lookup({ account: verdict.number });
                verdict.client = { callRef: l.call_ref, match: l.match, canVerify: l.can_verify === true };
            } catch (e) {
                Object.assign(verdict, { ok: false, reason: 'lookup_failed' });
                log(`lookup for ${maskNumber(ev.from)}: ${e.message}`);
            }
            // The lookup awaited: another call may have taken the last slot meanwhile.
            if (verdict.ok && (stopping || active() >= cfg.maxConcurrent)) {
                Object.assign(verdict, { ok: false, reason: 'busy' });
                platform.end({ account: verdict.number, callRef: verdict.client.callRef }).catch(() => {});
            }
        }
        if (!verdict.ok) {
            log(`incoming from ${maskNumber(ev.from)} rejected: ${verdict.reason}`);
            try { await acs.reject({ incomingCallContext: ev.incomingCallContext, reason: verdict.reason === 'busy' ? 'busy' : 'forbidden' }); } catch (e) { log(`reject: ${e.message}`); }
            return;
        }
        const callId = crypto.randomBytes(9).toString('base64url');
        const token = crypto.randomBytes(24).toString('base64url');
        const base = cfg.publicUrl;
        const c = { number: verdict.number, kind: verdict.kind ?? 'staff', client: verdict.client ?? null, token, createdAt: now(), callConnectionId: null, connectedAt: null, engine: null, ws: null, ended: false };
        calls.set(callId, c);
        c.expiry = setTimer(() => { if (!c.ws) endCall(callId, 'no_media'); }, PENDING_TTL_MS);
        // shutdown awaits this too: a call ended while answer() is in flight had no leg for endCall to hang up.
        c.answering = Promise.resolve().then(() => acs.answer({
            incomingCallContext: ev.incomingCallContext,
            callbackUri: `${base}/acs/callbacks/${callId}?token=${token}`,
            transportUrl: `${base.replace(/^http/, 'ws')}/media/${callId}?token=${token}`,
            sampleRate: cfg.sampleRate,
        })).then(async (out) => {
            if (out?.callConnectionId) c.callConnectionId = out.callConnectionId;
            log(`call ${callId} answered for ${maskNumber(verdict.number)} as ${c.kind}${c.client ? ` (${c.client.match})` : ''} (budget ${guard.budgetForCall()} s)`);
            if (c.ended && c.callConnectionId) {
                await Promise.resolve().then(() => acs.hangUp(c.callConnectionId)).catch((e) => log(`hangup ${callId} (ended while answering): ${e.message}`));
            }
        }, (e) => {
            log(`answer ${callId}: ${e.message}`);
            endCall(callId, 'answer_failed');
        });
        await c.answering;
    }

    function startEngine(callId, c, ws) {
        const player = new Player({ send: (frame) => { if (ws.readyState === 1) ws.send(frame); }, sampleRate: cfg.sampleRate, setTimer, clearTimer, now });
        const ctx = {
            cfg, callId, number: c.number, kind: c.kind, client: c.client, pin: cfg.pins.get(c.number), guard, player, speech, platform, openSocket,
            budgetSeconds: guard.budgetForCall(),
            hangUp: () => hangUp(callId),
            log: (m) => log(`call ${callId}: ${m}`),
            metric: (row) => metric(callId, row),
            setTimer, clearTimer, now,
        };
        c.engine = cfg.engine === 'voicelive' ? new VoiceLiveCall(ctx) : new CascadeCall(ctx);
        c.connectedAt = c.connectedAt ?? now();
        c.recordedMs = 0;
        // Minutes go to disk while the call runs (t44 a1 LOW-3): a crash mid-call still counts them.
        const flush = () => {
            if (c.ended) return;
            guard.record((now() - c.connectedAt - c.recordedMs) / 1000);
            c.recordedMs = now() - c.connectedAt;
            c.flushTimer = setTimer(flush, cfg.usageFlushMs);
        };
        c.flushTimer = setTimer(flush, cfg.usageFlushMs);
        c.engine.start();
    }

    const server = http.createServer(async (req, res) => {
        const url = new URL(req.url, 'http://local');
        try {
            if (req.method === 'GET' && url.pathname === '/healthz') return json(res, stopping ? 503 : 200, { ok: !stopping, engine: cfg.engine, active: active() });
            if (req.method === 'POST' && url.pathname === '/acs/incoming') {
                if (!sameToken(url.searchParams.get('token'), cfg.webhookToken)) return json(res, 401, { error: 'unauthorized' });
                const parsed = parseEventGrid(JSON.parse((await readBody(req)) || '[]'));
                if (parsed.validationCode) return json(res, 200, { validationResponse: parsed.validationCode });
                json(res, 200, { ok: true });
                for (const ev of parsed.incoming) await onIncoming(ev);
                return;
            }
            const cb = url.pathname.match(/^\/acs\/callbacks\/([A-Za-z0-9_-]{8,32})$/);
            if (req.method === 'POST' && cb) {
                const c = calls.get(cb[1]);
                if (!c || !sameToken(url.searchParams.get('token'), c.token)) return json(res, 401, { error: 'unauthorized' });
                const events = parseCallbacks(JSON.parse((await readBody(req)) || '[]'));
                json(res, 200, { ok: true });
                for (const ev of events) {
                    if (ev.callConnectionId && !c.callConnectionId) c.callConnectionId = ev.callConnectionId;
                    if (ev.type === 'CallConnected' && !c.connectedAt) c.connectedAt = now();
                    if (ev.type === 'CallDisconnected') endCall(cb[1], 'disconnected');
                }
                return;
            }
            return json(res, 404, { error: 'not_found' });
        } catch (e) {
            if (!res.headersSent) json(res, e.status ?? 400, { error: e.status === 413 ? 'too_large' : 'bad_request' });
        }
    });

    const wss = new WebSocketServer({ noServer: true, maxPayload: 256 * 1024 });
    server.on('upgrade', (req, socket, head) => {
        const url = new URL(req.url, 'http://local');
        const m = url.pathname.match(/^\/media\/([A-Za-z0-9_-]{8,32})$/);
        const c = m ? calls.get(m[1]) : null;
        if (!c || c.ended || c.ws || !sameToken(url.searchParams.get('token'), c.token)) {
            socket.write('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n');
            socket.destroy();
            return;
        }
        wss.handleUpgrade(req, socket, head, (ws) => {
            c.ws = ws;
            clearTimer(c.expiry);
            const callId = m[1];
            startEngine(callId, c, ws);
            const frameBytes = Math.round(cfg.sampleRate * 2 * 0.02);
            ws.on('message', (data, isBinary) => {
                if (isBinary) return;
                const msg = parseMediaMessage(data, { frameBytes });
                if (msg.kind === 'audio') c.engine?.audio(msg.pcm);
                else if (msg.kind === 'metadata' && msg.sampleRate && msg.sampleRate !== cfg.sampleRate) {
                    log(`call ${callId}: ACS streams ${msg.sampleRate} Hz, expected ${cfg.sampleRate}`);
                }
            });
            ws.on('close', () => endCall(callId, 'media_closed'));
            ws.on('error', () => endCall(callId, 'media_error'));
        });
    });

    /** Stop: refuse new calls, end every call (hangs up its ACS leg, closes its media socket), then the HTTP server. */
    async function shutdown() {
        stopping = true;
        const hangUps = [...calls.entries()].flatMap(([id, c]) => [endCall(id, 'shutdown'), c.answering]);
        for (const ws of wss.clients) ws.terminate();
        let cap;
        await Promise.race([Promise.allSettled(hangUps), new Promise((r) => { cap = setTimeout(r, 5000); })]);
        clearTimeout(cap);
        await new Promise((r) => { server.closeAllConnections?.(); server.close(() => r()); });
    }

    return { server, calls, endCall, shutdown };
}
