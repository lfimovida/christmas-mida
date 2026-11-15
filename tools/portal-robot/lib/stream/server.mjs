// LF-1560 (fatia 2) — the stream service: Laravel creates sessions over
// signed HTTP, the client's page attaches over a WebSocket with a one-time
// ticket, results go back to Laravel over signed HTTP callbacks.
//
//   POST   /sessions          signed  {sid, portal, docs, allow_issue, year?}
//   DELETE /sessions/<sid>    signed  ends and destroys a session
//   GET    /healthz                   {ok, sessions, version?, launcher?: 'up'|'down'} (launcher: remote launcher only;
//                                      version: buildFingerprint() of the image tag, never the tag itself)
//   WS     /ws                        first message {type:'hello', ticket}
//
// Callbacks: POST <callbackBase>/internal/portal-robot/sessions/<sid>/<kind>
// (kind = streaming | authenticated | failed | result | closed), signed the same way.
// `closed` (LF-1628) always comes last, after the session browser is destroyed.
//
// Logging goes through makeLogger (an allowlist of fields). WebSocket
// messages are never logged; neither are request bodies.
import { createHash } from 'node:crypto';
import http from 'node:http';
import { WebSocketServer } from 'ws';
import { DOC_IDS } from '../collectors.mjs';
import { portalOf, resolveHosts } from '../hosts.mjs';
import { makeLogger, safeErrorNote } from '../safe.mjs';
import { SIGNATURE_HEADER, signRequest, verifyRequest, verifyTicket } from './sign.mjs';
import { StreamSession } from './session.mjs';

const SID_RE = /^[A-Za-z0-9-]{16,64}$/;
const MAX_BODY = 16 * 1024;

function readBody(req, limit = MAX_BODY) {
    return new Promise((resolve, reject) => {
        let size = 0;
        const chunks = [];
        req.on('data', (c) => {
            size += c.length;
            if (size > limit) {
                reject(new Error('too_large'));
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
    res.writeHead(status, { 'content-type': 'application/json', 'cache-control': 'no-store' });
    res.end(obj === undefined ? '' : JSON.stringify(obj));
};

/**
 * @param {object} o
 * @param {string} o.secret              shared with Laravel (PORTAL_ROBOT_STREAM_SECRET)
 * @param {string} o.callbackBase        Laravel's internal base URL
 * @param {object} o.launcher            LocalChromeLauncher | DockerLauncher
 * @param {object} [o.hosts]             portal origin overrides (tests: the mock)
 * @param {string[]} [o.allowedOrigins]  Origin headers accepted on the WebSocket (the app's URL)
 * @param {number} [o.maxSessions]
 * @param {object} [o.timeouts] [o.robotTimeouts]
 * @param {Function} [o.log]
 * @param {typeof fetch} [o.fetch]
 */

/**
 * LF-100726 — what the public /healthz reports instead of the image tag: "b-" and the
 * first 16 hex of sha256("lf-portal-robot\n" + tag). It changes with every build, so a
 * deploy can still tell the new robot from the old one (deploy/wait-portal-idle.sh
 * computes the same value), but it does not say which commit runs.
 * Test vector: buildFingerprint('prod-abc') === 'b-5b63b4260349e916'.
 */
export function buildFingerprint(tag) {
    return 'b-' + createHash('sha256').update('lf-portal-robot\n' + String(tag)).digest('hex').slice(0, 16);
}

export async function startStreamServer(o) {
    const log = o.log || makeLogger();
    const hosts = resolveHosts(o.hosts);
    const maxSessions = o.maxSessions ?? 3;
    const doFetch = o.fetch || fetch;
    const sessions = new Map();
    const usedNonces = new Map(); // nonce → exp
    let launcherHealth = { up: false, at: -Infinity, pending: null };
    const allowedOrigins = new Set((o.allowedOrigins || []).map((s) => new URL(s).origin));

    async function callback(sid, kind, payload) {
        const path = `/internal/portal-robot/sessions/${sid}/${kind}`;
        const body = JSON.stringify(payload);
        // LOW-5: every callback is retried with backoff; Laravel treats a
        // repeat as a no-op (409 session_over / same state), so this is idempotent
        const attempts = kind === 'result' ? 5 : 4;
        for (let i = 0; i < attempts; i++) {
            try {
                const r = await doFetch(o.callbackBase.replace(/\/$/, '') + path, {
                    method: 'POST',
                    headers: { 'content-type': 'application/json', accept: 'application/json', [SIGNATURE_HEADER]: signRequest(o.secret, 'POST', path, body) },
                    body,
                    signal: AbortSignal.timeout(60_000),
                });
                log('callback', { sid, step: kind, status: String(r.status) });
                if (r.status < 500) return;
            } catch (e) {
                log('callback_failed', { sid, step: kind, reason: safeErrorNote(e) });
            }
            if (i < attempts - 1) await new Promise((r) => setTimeout(r, (o.retryBaseMs ?? 500) * 2 ** i));
        }
        if (kind === 'result') throw new Error('result_not_delivered');
    }

    async function create(body) {
        let req;
        try {
            req = JSON.parse(body);
        } catch {
            return [400, { error: 'invalid_json' }];
        }
        const { sid, portal } = req || {};
        const docs = Array.isArray(req?.docs) ? [...new Set(req.docs)] : [];
        if (typeof sid !== 'string' || !SID_RE.test(sid)) return [400, { error: 'invalid_sid' }];
        if (portal !== 'at' && portal !== 'ss') return [400, { error: 'invalid_portal' }];
        if (!docs.length || docs.some((d) => !DOC_IDS.includes(d) || portalOf(d) !== portal)) return [400, { error: 'invalid_docs' }];
        // MED-2: the holder's NIF as HMAC(secret) — never the NIF itself
        if (typeof req.nif_hmac !== 'string' || !/^[a-f0-9]{64}$/.test(req.nif_hmac)) return [400, { error: 'invalid_identity' }];
        if (sessions.has(sid)) return [409, { error: 'exists' }];
        if (sessions.size >= maxSessions) return [503, { error: 'busy' }];

        const session = new StreamSession({
            sid,
            portal,
            docs,
            allowIssue: req.allow_issue === true,
            year: Number.isInteger(req.year) ? req.year : null,
            hosts,
            launcher: o.launcher,
            log,
            timeouts: o.timeouts,
            robotTimeouts: o.robotTimeouts,
            expectNifHmac: req.nif_hmac,
            identityKey: o.secret,
            notify: (kind, payload) => callback(sid, kind, payload),
            onEnd: () => sessions.delete(sid),
        });
        sessions.set(sid, session);
        try {
            await session.start();
        } catch (e) {
            log('session_start_failed', { sid, reason: safeErrorNote(e) });
            await session.end('failed', 'start_failed');
            return [502, { error: 'start_failed' }];
        }
        return [201, { sid, state: session.state }];
    }

    const server = http.createServer(async (req, res) => {
        try {
            // LF-100690: inside the try, so a malformed request target is a 400, not a crash
            const url = new URL(req.url, 'http://localhost');
            if (req.method === 'GET' && url.pathname === '/healthz') {
                // LF-100699: with the remote launcher, a robot is only usable when the launcher answers too.
                // Cached: this route is public, and must not turn into one launcher call per request.
                const body = { ok: true, sessions: sessions.size };
                // LF-100614: the image tag this robot runs, so a deploy can tell the new one from the old
                // LF-100726: a fingerprint, not the tag: this route is public, and the tag
                // (prod-<git sha>) says which commit runs. The deploy hashes the tag it expects.
                if (o.version) body.version = buildFingerprint(o.version);
                if (typeof o.launcher?.healthy === 'function') {
                    // concurrent requests share the check in flight (validation of #975)
                    if (!launcherHealth.pending && Date.now() - launcherHealth.at >= (o.launcherHealthTtlMs ?? 10_000)) {
                        launcherHealth.pending = Promise.resolve(o.launcher.healthy())
                            .catch(() => false)
                            .then((up) => {
                                launcherHealth = { up, at: Date.now(), pending: null };
                                return up;
                            });
                    }
                    body.launcher = (await (launcherHealth.pending ?? launcherHealth.up)) ? 'up' : 'down';
                }
                return json(res, 200, body);
            }
            const signed = (body) => verifyRequest(o.secret, req.headers[SIGNATURE_HEADER], req.method, url.pathname, body);
            if (req.method === 'POST' && url.pathname === '/sessions') {
                const body = await readBody(req);
                if (!signed(body)) return json(res, 401, { error: 'signature' });
                const [status, out] = await create(body);
                return json(res, status, out);
            }
            const m = /^\/sessions\/([A-Za-z0-9-]{16,64})$/.exec(url.pathname);
            if (req.method === 'DELETE' && m) {
                const body = await readBody(req);
                if (!signed(body)) return json(res, 401, { error: 'signature' });
                const s = sessions.get(m[1]);
                // LF-1628: answered at once; the session ends (logout, kill, `closed` callback) on its own
                if (s) s.fail('cancelled').catch(() => {});
                return json(res, 204);
            }
            return json(res, 404, { error: 'not_found' });
        } catch (e) {
            log('http_error', { reason: safeErrorNote(e) });
            if (!res.headersSent) json(res, 400, { error: 'bad_request' });
        }
    });

    const wss = new WebSocketServer({ noServer: true, maxPayload: 4096, perMessageDeflate: false });
    server.on('upgrade', (req, socket, head) => {
        // LF-100690 (audit #57): anything thrown or emitted here before the ticket is
        // checked would be uncaught and stop the whole service (every live session).
        socket.on('error', (e) => log('upgrade_socket_error', { reason: safeErrorNote(e) }));
        let url;
        try {
            url = new URL(req.url, 'http://localhost');
        } catch {
            socket.end('HTTP/1.1 400 Bad Request\r\n\r\n');
            return;
        }
        if (url.pathname !== '/ws' || (allowedOrigins.size && !allowedOrigins.has(String(req.headers.origin || '')))) {
            socket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
            return;
        }
        wss.handleUpgrade(req, socket, head, (ws) => {
            // an oversized or malformed frame before the hello: ws closes the connection itself
            ws.on('error', (e) => log('ws_error', { reason: safeErrorNote(e) }));
            const helloTimer = setTimeout(() => ws.close(4401, 'no_ticket'), 10_000);
            ws.once('message', (data, isBinary) => {
                clearTimeout(helloTimer);
                // LF-100690: a throw in this listener would be uncaught and stop the whole
                // service; whatever goes wrong with one hello only closes that connection
                try {
                    let hello = null;
                    try {
                        hello = isBinary ? null : JSON.parse(String(data));
                    } catch {
                        /* dropped */
                    }
                    const t = hello && hello.type === 'hello' ? verifyTicket(o.secret, hello.ticket) : null;
                    const now = Math.floor(Date.now() / 1000);
                    for (const [n, exp] of usedNonces) if (exp < now) usedNonces.delete(n);
                    if (!t || usedNonces.has(t.n)) {
                        log('ticket_refused', {});
                        ws.close(4401, 'ticket');
                        return;
                    }
                    usedNonces.set(t.n, t.exp);
                    const session = sessions.get(t.sid);
                    if (!session) {
                        ws.close(4404, 'no_session');
                        return;
                    }
                    session.attach(ws, t.tab);
                } catch (e) {
                    log('hello_failed', { reason: safeErrorNote(e) });
                    ws.close(4400, 'hello');
                }
            });
        });
    });

    await new Promise((r) => server.listen(o.port ?? 0, o.host ?? '127.0.0.1', r));
    const port = server.address().port;
    log('listening', { step: String(port) });
    return {
        port,
        url: `http://${o.host ?? '127.0.0.1'}:${port}`,
        sessions,
        async close() {
            await Promise.all([...sessions.values()].map((s) => s.fail('service_stopping')));
            for (const c of wss.clients) c.terminate();
            await new Promise((r) => server.close(r));
        },
    };
}
