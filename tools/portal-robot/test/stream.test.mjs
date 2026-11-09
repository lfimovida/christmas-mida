// LF-1560 (fatia 2) — the streamed login end to end against the mock portal:
// a real headless Chrome per session, the egress allowlist proxy, the stream
// server, a WebSocket "client page" that clicks and types like a person, and
// a fake Laravel receiving the signed callbacks.
//
// The central assertion: the NIF and password typed through the stream reach
// the (mock) portal, and appear NOWHERE on our side — not in the service's
// logs, not on stdout/stderr, not in the callbacks to Laravel, not in the
// session's browser profile, not on disk after the session.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { after, before, describe, test } from 'node:test';
import WebSocket from 'ws';
import { allowListForHosts, startEgressProxy } from '../lib/stream/egress.mjs';
import { VIEWPORT } from '../lib/stream/input.mjs';
import { nifHmac } from '../lib/identity.mjs';
import { LocalChromeLauncher, findChrome } from '../lib/stream/launcher.mjs';
import { startStreamServer } from '../lib/stream/server.mjs';
import { SIGNATURE_HEADER, mintTicket, signRequest, verifyRequest } from '../lib/stream/sign.mjs';
import { makeLogger } from '../lib/safe.mjs';
import { LOGIN_POINTS, startMockPortal } from './mock-portal.mjs';

const SECRET = 'stream-test-secret-0123456789-0123456789';
const ORIGIN = 'http://app.test';
const NIF = '999888777';
const PASSWORD = 'Pw-Zx9!q-segredo-ÿ';
const ROBOT_TIMEOUTS = { nav: 15_000, element: 5_000, pdf: 10_000, ssoGrace: 1_500 };
const FAST = { authStable: 500, poll: 150 };
// the mock's logged-in taxpayer is the holder (MED-2): Laravel sends HMAC(secret, holder NIF)
const HOLDER_HMAC = nifHmac(SECRET, '999999990');
const TAB = 'b'.repeat(16);

let sidCounter = 0;
const newSid = () => `sid-${process.pid}-${Date.now()}-${++sidCounter}`.padEnd(20, 'x');

/** Every byte the process writes, while a test runs. */
function captureOutput() {
    const chunks = [];
    const orig = { out: process.stdout.write, err: process.stderr.write };
    process.stdout.write = function (c, ...a) {
        chunks.push(String(c));
        return orig.out.call(this, c, ...a);
    };
    process.stderr.write = function (c, ...a) {
        chunks.push(String(c));
        return orig.err.call(this, c, ...a);
    };
    return {
        text: () => chunks.join(''),
        restore() {
            process.stdout.write = orig.out;
            process.stderr.write = orig.err;
        },
    };
}

function walk(dir) {
    const out = [];
    let entries = [];
    try {
        entries = fs.readdirSync(dir, { withFileTypes: true });
    } catch {
        return out;
    }
    for (const e of entries) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) out.push(...walk(p));
        else if (e.isFile()) out.push(p);
    }
    return out;
}

/** Files under dir containing any needle (utf8 or utf16le). */
function filesContaining(dir, needles) {
    const hits = [];
    for (const f of walk(dir)) {
        let buf;
        try {
            buf = fs.readFileSync(f);
        } catch {
            continue;
        }
        for (const n of needles) {
            if (buf.includes(Buffer.from(n, 'utf8')) || buf.includes(Buffer.from(n, 'utf16le'))) hits.push(`${path.relative(dir, f)} ⊃ ${n === PASSWORD ? 'PASSWORD' : 'NIF'}`);
        }
    }
    return hits;
}

/** Polls until cond() is true (teardown of a browser takes a moment under load). */
async function waitFor(cond, ms) {
    const deadline = Date.now() + ms;
    while (!cond() && Date.now() < deadline) await new Promise((r) => setTimeout(r, 100));
}

const alive = (pid) => {
    try {
        process.kill(pid, 0);
        return true;
    } catch {
        return false;
    }
};

/**
 * delay: {kind: ms} holds that callback's answer; failFirst: {kind: n} answers
 * the first n of that kind with 503 (the service must retry).
 */
async function startFakeLaravel({ delay = {}, failFirst = {} } = {}) {
    const calls = [];
    const seen = {};
    const server = http.createServer((req, res) => {
        let body = '';
        req.on('data', (c) => (body += c));
        req.on('end', async () => {
            const u = new URL(req.url, 'http://x');
            const m = /^\/internal\/portal-robot\/sessions\/([^/]+)\/([a-z]+)$/.exec(u.pathname);
            const ok = verifyRequest(SECRET, req.headers[SIGNATURE_HEADER], req.method, u.pathname, body);
            const kind = m && m[2];
            seen[kind] = (seen[kind] || 0) + 1;
            const status = !ok ? 401 : seen[kind] <= (failFirst[kind] || 0) ? 503 : 200;
            calls.push({ sid: m && m[1], kind, signed: ok, status, raw: body, body: JSON.parse(body || '{}') });
            if (delay[kind]) await new Promise((r) => setTimeout(r, delay[kind]));
            res.writeHead(status, { 'content-type': 'application/json' }).end('{}');
        });
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    return { url: `http://127.0.0.1:${server.address().port}`, calls, close: () => new Promise((r) => server.close(r)) };
}

describe('streamed login against the mock portal', { skip: findChrome() ? false : 'no Chrome installed' }, () => {
    let mock, egress, laravel, stream, logLines, launched, profilesSeen;

    before(async () => {
        mock = await startMockPortal({ atLoggedIn: false, ssLoggedIn: false });
        logLines = [];
        const log = makeLogger((l) => logLines.push(l));
        egress = await startEgressProxy({ allow: allowListForHosts(mock.hosts), log });
        launched = [];
        profilesSeen = [];
        // the real launcher, plus a look inside the profile after Chrome exited and right before it is deleted
        const local = new LocalChromeLauncher({
            proxyUrl: egress.url,
            onBeforeRemove: (dir) => profilesSeen.push({ dir, hits: filesContaining(dir, [PASSWORD, NIF]) }),
        });
        const launcher = {
            async launch(sid) {
                const h = await local.launch(sid);
                launched.push(h.pid, h.chromePid);
                return h;
            },
        };
        laravel = await startFakeLaravel();
        stream = await startStreamServer({
            secret: SECRET,
            callbackBase: laravel.url,
            launcher,
            hosts: mock.hosts,
            allowedOrigins: [ORIGIN],
            log,
            timeouts: FAST,
            robotTimeouts: ROBOT_TIMEOUTS,
        });
    });

    after(async () => {
        await stream?.close();
        await egress?.close();
        await mock?.close();
        await laravel?.close();
        for (const pid of launched) if (pid && alive(pid)) process.kill(pid, 'SIGKILL');
    });

    async function create(body, { sign = true, base = stream.url } = {}) {
        const raw = JSON.stringify({ nif_hmac: HOLDER_HMAC, ...body });
        const r = await fetch(`${base}/sessions`, {
            method: 'POST',
            headers: { 'content-type': 'application/json', ...(sign ? { [SIGNATURE_HEADER]: signRequest(SECRET, 'POST', '/sessions', raw) } : {}) },
            body: raw,
        });
        return { status: r.status, body: await r.json().catch(() => null) };
    }

    /** A client page: connects, says hello, collects phases and frames. */
    function client(ticket, { origin = ORIGIN, base = stream.url } = {}) {
        const ws = new WebSocket(`${base.replace('http', 'ws')}/ws`, { origin });
        const phases = [];
        let frames = 0;
        let firstFrame = null;
        const frameTimes = []; // LF-100686: when each frame arrived
        const phaseTimes = []; // LF-100686: when each phase arrived, and how many frames had arrived by then
        const waiters = [];
        const check = () => {
            for (const w of [...waiters]) if (w.pred()) {
                waiters.splice(waiters.indexOf(w), 1);
                w.resolve();
            }
        };
        let closed = null;
        ws.on('open', () => ws.send(JSON.stringify({ type: 'hello', ticket })));
        ws.on('message', (data, isBinary) => {
            if (isBinary) {
                frames += 1;
                frameTimes.push(Date.now());
                firstFrame = firstFrame || data;
            } else {
                const m = JSON.parse(String(data));
                if (m.type === 'phase') {
                    phases.push(m);
                    phaseTimes.push({ phase: m.phase, at: Date.now(), frames }); // LF-100686
                }
            }
            check();
        });
        ws.on('close', (code) => {
            closed = code;
            check();
        });
        ws.on('error', () => {});
        const until = (pred, ms = 60_000, what = 'condition') =>
            new Promise((resolve, reject) => {
                if (pred()) return resolve();
                const t = setTimeout(() => reject(new Error(`timeout waiting for ${what}; phases=${JSON.stringify(phases)} closed=${closed}`)), ms);
                waiters.push({ pred, resolve: () => (clearTimeout(t), resolve()) });
            });
        const send = (m) => ws.send(JSON.stringify(m));
        const click = ([x, y]) => {
            const nx = x / (VIEWPORT.width - 1);
            const ny = y / (VIEWPORT.height - 1);
            send({ t: 'm', a: 'move', x: nx, y: ny });
            send({ t: 'm', a: 'down', x: nx, y: ny, b: 'left', c: 1 });
            send({ t: 'm', a: 'up', x: nx, y: ny, b: 'left', c: 1 });
        };
        return {
            ws, phases, send, click, until, frameTimes, phaseTimes,
            get frames() { return frames; },
            get firstFrame() { return firstFrame; },
            get closed() { return closed; },
            phase: (p) => until(() => phases.some((x) => x.phase === p), 60_000, `phase ${p}`),
        };
    }

    async function login(c) {
        await c.until(() => c.frames > 0, 20_000, 'a frame');
        await new Promise((r) => setTimeout(r, 300));
        c.click(LOGIN_POINTS.username);
        c.send({ t: 'x', s: NIF });
        c.click(LOGIN_POINTS.password);
        c.send({ t: 'x', s: PASSWORD });
        c.send({ t: 'k', a: 'down', k: 'Enter' });
        c.send({ t: 'k', a: 'up', k: 'Enter' });
    }

    test('AT: the client logs in through the stream, the robot collects, nothing of the login is kept', async () => {
        const out = captureOutput();
        const tmpBefore = new Set(fs.readdirSync(os.tmpdir()));
        try {
            const sid = newSid();
            const created = await create({ sid, portal: 'at', docs: ['at_irs', 'at_domicilio'], allow_issue: false });
            assert.equal(created.status, 201, JSON.stringify(created.body));
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB));
            await c.phase('login');
            await login(c);
            await c.phase('collecting');
            // input is closed once logged in: this must not reach the page
            c.send({ t: 'x', s: 'late-input' });
            await c.phase('done');
            await c.until(() => c.closed !== null, 20_000, 'socket close');

            // the screencast sent real JPEG frames
            assert.ok(c.frames > 0);
            assert.equal(c.firstFrame[0], 0xff);
            assert.equal(c.firstFrame[1], 0xd8);

            // the keystrokes reached the portal — and only the portal
            assert.deepEqual(mock.state.humanLogins, [{ portal: 'at', username: NIF, password: PASSWORD }]);

            // the robot's work went to Laravel, signed; LF-1628: `closed` last, once the browser is gone
            await waitFor(() => laravel.calls.some((x) => x.sid === sid && x.kind === 'closed'), 15_000);
            const mine = laravel.calls.filter((x) => x.sid === sid);
            assert.deepEqual(mine.map((x) => x.kind), ['streaming', 'authenticated', 'result', 'closed']);
            assert.deepEqual(mine.at(-1).body, { state: 'done', reason: null, entered: true, logout: 'ok' });
            assert.ok(mock.state.atLoggedOut, 'the robot logged out of the portal');
            const events = logLines.map((l) => JSON.parse(l));
            const destroyedAt = events.findIndex((l) => l.event === 'session_destroyed' && l.sid === sid);
            const closedAt = events.findIndex((l) => l.event === 'callback' && l.sid === sid && l.step === 'closed');
            assert.ok(destroyedAt >= 0 && closedAt > destroyedAt, '`closed` is sent after the session browser is destroyed');
            assert.ok(mine.every((x) => x.signed));
            const result = mine.find((x) => x.kind === 'result').body;
            assert.deepEqual(result.manifest.results.map((r) => [r.doc, r.status]), [['at_irs', 'ok'], ['at_domicilio', 'ok']]);
            for (const r of result.manifest.results) assert.equal(Buffer.from(result.files[r.file], 'base64').subarray(0, 5).toString(), '%PDF-');
            assert.deepEqual(c.phases.find((p) => p.phase === 'done').results.map((r) => r.status), ['ok', 'ok']);

            // the session is gone: browser process, profile, output folder
            await waitFor(() => stream.sessions.size === 0, 15_000);
            assert.equal(stream.sessions.size, 0);
            for (const pid of launched) if (pid) assert.ok(!alive(pid), `chrome/watchdog ${pid} still running`);
            const fresh = fs.readdirSync(os.tmpdir()).filter((n) => !tmpBefore.has(n));
            assert.deepEqual(fresh.filter((n) => n.startsWith('lf1560-')), []);
            // LOW-10: whatever else appeared in /tmp meanwhile (Chrome's own temp files included), read after Chrome exited
            const tmpHits = fresh.flatMap((n) => {
                const full = path.join(os.tmpdir(), n);
                try {
                    if (fs.statSync(full).isDirectory()) return filesContaining(full, [PASSWORD, NIF]);
                    const buf = fs.readFileSync(full);
                    return [PASSWORD, NIF].some((x) => buf.includes(Buffer.from(x, 'utf8')) || buf.includes(Buffer.from(x, 'utf16le'))) ? [n] : [];
                } catch {
                    return [];
                }
            });
            assert.deepEqual(tmpHits, [], 'typed input found in a temp file');

            // NOTHING of the login on our side
            const needles = [PASSWORD, NIF, 'late-input'];
            const everything = [logLines.join('\n'), out.text(), ...laravel.calls.map((x) => x.raw)].join('\n');
            for (const n of needles) assert.ok(!everything.includes(n), `found typed input in logs/output/callbacks`);
            assert.deepEqual(profilesSeen.flatMap((p) => p.hits), [], 'typed input found in the session browser profile');
            // what the log does say: counts and phases, no keys
            const destroyed = logLines.map((l) => JSON.parse(l)).find((l) => l.event === 'session_destroyed' && l.sid === sid);
            assert.ok(destroyed.count > 0);
        } finally {
            out.restore();
        }
    });

    test('SS: the CAS login is detected after the client goes through it', async () => {
        const sid = newSid();
        assert.equal((await create({ sid, portal: 'ss', docs: ['ss_nao_divida'] })).status, 201);
        const c = client(mintTicket(SECRET, sid));
        await c.phase('login');
        await login(c);
        await c.phase('done');
        const result = laravel.calls.find((x) => x.sid === sid && x.kind === 'result').body;
        assert.equal(result.manifest.results[0].status, 'ok');
        assert.deepEqual(mock.state.humanLogins.at(-1), { portal: 'ss', username: NIF, password: PASSWORD });
    });

    test('idle during the login: the session ends, Laravel is told, the browser is destroyed', async () => {
        const s2 = await startStreamServer({
            secret: SECRET,
            callbackBase: laravel.url,
            launcher: { launch: async (sid) => { const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch(sid); launched.push(h.pid, h.chromePid); return h; } },
            hosts: mock.hosts,
            allowedOrigins: [ORIGIN],
            log: () => {},
            timeouts: { ...FAST, idle: 1_500 },
        });
        try {
            const sid = newSid();
            const raw = JSON.stringify({ sid, portal: 'at', docs: ['at_irs'], nif_hmac: HOLDER_HMAC });
            const r = await fetch(`${s2.url}/sessions`, { method: 'POST', headers: { [SIGNATURE_HEADER]: signRequest(SECRET, 'POST', '/sessions', raw) }, body: raw });
            assert.equal(r.status, 201);
            const ws = new WebSocket(`${s2.url.replace('http', 'ws')}/ws`, { origin: ORIGIN });
            const msgs = [];
            ws.on('message', (d, bin) => !bin && msgs.push(JSON.parse(String(d))));
            ws.on('open', () => ws.send(JSON.stringify({ type: 'hello', ticket: mintTicket(SECRET, sid) })));
            const code = await new Promise((resolve) => ws.on('close', resolve));
            assert.equal(code, 1000);
            assert.ok(msgs.some((m) => m.phase === 'ended' && m.reason === 'idle_timeout'));
            const failed = laravel.calls.find((x) => x.sid === sid && x.kind === 'failed');
            assert.deepEqual(failed.body, { reason: 'idle_timeout', phase: 'login' });
            await waitFor(() => s2.sessions.size === 0, 15_000);
            assert.equal(s2.sessions.size, 0);
            // LF-1628: nobody got in, so nothing to log out of — and the platform is told so
            await waitFor(() => laravel.calls.some((x) => x.sid === sid && x.kind === 'closed'), 10_000);
            assert.deepEqual(laravel.calls.find((x) => x.sid === sid && x.kind === 'closed').body, { state: 'failed', reason: 'idle_timeout', entered: false, logout: 'none' });
        } finally {
            await s2.close();
        }
    });

    test('LF-1628: the client got in but the login time ran out first: the portal session is ended before the browser goes', async () => {
        // the login is never «detected» (authStable huge), so the login timer ends the session on an authenticated page
        const s4 = await startStreamServer({
            secret: SECRET,
            callbackBase: laravel.url,
            launcher: { launch: async (sid) => { const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch(sid); launched.push(h.pid, h.chromePid); return h; } },
            hosts: mock.hosts,
            allowedOrigins: [ORIGIN],
            log: () => {},
            timeouts: { ...FAST, authStable: 600_000, login: 8_000 },
        });
        try {
            mock.state.atLoggedOut = false;
            const sid = newSid();
            const raw = JSON.stringify({ sid, portal: 'at', docs: ['at_irs'], nif_hmac: HOLDER_HMAC });
            const r = await fetch(`${s4.url}/sessions`, { method: 'POST', headers: { [SIGNATURE_HEADER]: signRequest(SECRET, 'POST', '/sessions', raw) }, body: raw });
            assert.equal(r.status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: s4.url });
            await c.phase('login');
            await login(c);
            await c.phase('ended');
            await waitFor(() => laravel.calls.some((x) => x.sid === sid && x.kind === 'closed'), 20_000);
            assert.ok(!laravel.calls.some((x) => x.sid === sid && x.kind === 'result'), 'the robot never ran');
            assert.deepEqual(laravel.calls.find((x) => x.sid === sid && x.kind === 'closed').body, { state: 'failed', reason: 'login_timeout', entered: false, logout: 'ok' });
            assert.ok(mock.state.atLoggedOut, 'logged out of the portal before the kill');
        } finally {
            await s4.close();
        }
    });

    // LF-100686 — right after the login the AT sometimes shows its own error page («HTTP Status 404»)
    // for a moment; the client must never see it (nor the dashboard): the screen goes dark on the
    // first page off the login, while the stability check still decides when the robot starts.
    test('LF-100686: after the login no frame of the portal reaches the client, an AT error page included; the first pages are logged', async () => {
        const lines = [];
        const side = await sideServer(undefined, { timeouts: { ...FAST, authStable: 1_500 }, log: makeLogger((l) => lines.push(l)) });
        try {
            mock.state.atAfterLogin = 'error404';
            mock.state.errorPageServedAt = null;
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await c.phase('done');
            assert.ok(mock.state.errorPageServedAt, 'the mock showed its error page');
            const late = c.frameTimes.filter((t) => t > mock.state.errorPageServedAt + 200).length;
            assert.equal(late, 0, `frames of the portal reached the client after the login: ${late}`);
            // the screen goes dark as the error page arrives, and not one frame follows it
            const confirming = c.phaseTimes.find((p) => p.phase === 'confirming');
            assert.ok(confirming.at <= mock.state.errorPageServedAt + 200, `covered ${confirming.at - mock.state.errorPageServedAt} ms after the error page`);
            assert.equal(c.frames, confirming.frames, 'no frame after the screen was covered');
            const names = c.phases.map((p) => p.phase);
            assert.ok(names.includes('confirming') && names.indexOf('confirming') < names.indexOf('collecting'), names.join(','));
            const pages = lines.map((l) => JSON.parse(l)).filter((l) => l.event === 'post_login_page');
            assert.ok(pages.some((p) => p.path.endsWith('/geral/erro') && p.status === 404), JSON.stringify(pages));
            assert.ok(pages.some((p) => p.path.endsWith('/geral/dashboard') && p.status === 200), JSON.stringify(pages));
        } finally {
            await side.close();
        }
    });

    test('LF-100686: the portal goes back to its login page: the screen and the input come back', async () => {
        const side = await sideServer(undefined, { timeouts: { ...FAST, authStable: 1_500 } });
        try {
            mock.state.atAfterLogin = 'backToLogin';
            const loginsBefore = (mock.state.humanLogins || []).length;
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await c.phase('confirming');
            await c.until(() => c.phases.filter((p) => p.phase === 'login').length >= 2, 30_000, 'back to the login');
            const framesBack = c.frames;
            await c.until(() => c.frames > framesBack, 10_000, 'the login page on screen again');
            await login(c);
            await c.phase('done');
            assert.equal((mock.state.humanLogins || []).length - loginsBefore, 2, 'the second login, typed through the stream, reached the portal');
            assert.ok(!c.phases.some((p) => p.phase === 'ended'));
        } finally {
            await side.close();
        }
    });

    test('LF-100686: the portal drops the session to a page that is not the login (its public home): the screen comes back', async () => {
        const side = await sideServer(undefined, { timeouts: { ...FAST, authStable: 1_500 } });
        try {
            mock.state.atAfterLogin = 'dropToHome';
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await c.phase('confirming');
            await c.until(() => c.phases.filter((p) => p.phase === 'login').length >= 2, 15_000, 'the screen back after the drop');
            const framesBack = c.frames;
            await c.until(() => c.frames > framesBack, 10_000, 'the public home on screen');
            c.send({ t: 'cancel' }); // the client is in control again
            await c.until(() => c.phases.some((p) => p.phase === 'ended' && p.reason === 'cancelled_by_client'), 15_000, 'cancelled');
        } finally {
            await side.close();
        }
    });

    test('LF-100686: a second step on acesso.gov.pt (a code) stays on screen and takes input', async () => {
        const side = await sideServer(undefined, { timeouts: { ...FAST, authStable: 1_500 } });
        try {
            mock.state.atAfterLogin = 'secondFactor';
            mock.state.secondFactorServedAt = null;
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await waitFor(() => mock.state.secondFactorServedAt, 15_000);
            const at = mock.state.secondFactorServedAt;
            await c.until(() => c.frameTimes.some((t) => t > at + 500), 10_000, 'frames of the second step');
            assert.ok(!c.phases.some((p) => p.phase === 'confirming'), 'the screen stays on during the second step');
            await login(c); // the code goes in through the stream, like the password did
            await c.phase('done');
        } finally {
            await side.close();
        }
    });

    test('a session nobody attaches to ends on its own', async () => {
        const s3 = await startStreamServer({
            secret: SECRET,
            callbackBase: laravel.url,
            launcher: { launch: async (sid) => { const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch(sid); launched.push(h.pid, h.chromePid); return h; } },
            hosts: mock.hosts,
            log: () => {},
            timeouts: { ...FAST, attach: 1_000 },
        });
        try {
            const sid = newSid();
            const raw = JSON.stringify({ sid, portal: 'at', docs: ['at_irs'], nif_hmac: HOLDER_HMAC });
            await fetch(`${s3.url}/sessions`, { method: 'POST', headers: { [SIGNATURE_HEADER]: signRequest(SECRET, 'POST', '/sessions', raw) }, body: raw });
            const deadline = Date.now() + 15_000;
            while (!laravel.calls.some((x) => x.sid === sid && x.kind === 'failed') && Date.now() < deadline) await new Promise((r) => setTimeout(r, 100));
            assert.deepEqual(laravel.calls.find((x) => x.sid === sid && x.kind === 'failed').body, { reason: 'client_never_connected', phase: 'waiting' });
        } finally {
            await s3.close();
        }
    });

    test('refusals: unsigned create, bad / reused ticket, foreign Origin, docs of the other portal', async () => {
        assert.equal((await create({ sid: newSid(), portal: 'at', docs: ['at_irs'] }, { sign: false })).status, 401);
        assert.equal((await create({ sid: newSid(), portal: 'at', docs: ['ss_nao_divida'] })).status, 400);
        assert.equal((await create({ sid: 'short', portal: 'at', docs: ['at_irs'] })).status, 400);

        const sid = newSid();
        assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] })).status, 201);
        const closeCode = (c) => c.until(() => c.closed !== null, 15_000, 'close').then(() => c.closed);

        assert.equal(await closeCode(client('not-a-ticket')), 4401);
        assert.equal(await closeCode(client(mintTicket('wrong-secret-wrong-secret-wrong-secret', sid))), 4401);

        const foreign = new WebSocket(`${stream.url.replace('http', 'ws')}/ws`, { origin: 'https://evil.example' });
        const err = await new Promise((resolve) => foreign.on('error', resolve));
        assert.match(String(err.message), /403/);

        const ticket = mintTicket(SECRET, sid);
        const first = client(ticket);
        await first.phase('login');
        assert.equal(await closeCode(client(ticket)), 4401, 'a ticket works once');

        // Laravel cancels: DELETE ends it
        const del = await fetch(`${stream.url}/sessions/${sid}`, { method: 'DELETE', headers: { [SIGNATURE_HEADER]: signRequest(SECRET, 'DELETE', `/sessions/${sid}`, '') } });
        assert.equal(del.status, 204);
        assert.equal(await closeCode(first), 1000);
        assert.ok(first.phases.some((p) => p.phase === 'ended' && p.reason === 'cancelled'));
    });

    test('MED-1: one socket per session; another tab can neither attach nor type', async () => {
        const sid = newSid();
        assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] })).status, 201);
        const closeCode = (c) => c.until(() => c.closed !== null, 15_000, 'close').then(() => c.closed);
        const owner = client(mintTicket(SECRET, sid, 60, Date.now(), TAB));
        await owner.phase('login');
        await owner.until(() => owner.frames > 0, 20_000, 'a frame');
        await new Promise((r) => setTimeout(r, 300));
        owner.click(LOGIN_POINTS.username);

        // a second socket while the first is open: refused, whoever holds a valid ticket
        const attacker = client(mintTicket(SECRET, sid, 60, Date.now(), 'c'.repeat(16)));
        attacker.ws.on('open', () => attacker.send({ t: 'x', s: 'ATTACKER' }));
        assert.equal(await closeCode(attacker), 4409);
        const sameTabTwice = client(mintTicket(SECRET, sid, 60, Date.now(), TAB));
        assert.equal(await closeCode(sameTabTwice), 4409, 'not even the same tab replaces an open socket');

        // after a disconnect only the tab that started the session comes back
        owner.ws.close();
        await closeCode(owner);
        await new Promise((r) => setTimeout(r, 200));
        const otherTab = client(mintTicket(SECRET, sid, 60, Date.now(), 'd'.repeat(16)));
        otherTab.ws.on('open', () => otherTab.send({ t: 'x', s: 'ATTACKER' }));
        assert.equal(await closeCode(otherTab), 4403);
        const back = client(mintTicket(SECRET, sid, 60, Date.now(), TAB));
        await back.until(() => back.phases.filter((p) => p.phase === 'login').length > 0, 20_000, 'reattached');
        await login(back);
        await back.phase('done');
        // what reached the portal is exactly what the owner typed
        assert.deepEqual(mock.state.humanLogins.at(-1), { portal: 'at', username: NIF, password: PASSWORD });
        assert.ok(!JSON.stringify(mock.state.humanLogins).includes('ATTACKER'));
    });

    test('MED-2: a portal account that is not the holder\'s: nothing is collected', async () => {
        const sid = newSid();
        assert.equal((await create({ sid, portal: 'ss', docs: ['ss_nao_divida'], nif_hmac: nifHmac(SECRET, '123456789') })).status, 201);
        const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB));
        await c.phase('login');
        await login(c);
        await c.phase('done');
        const result = laravel.calls.find((x) => x.sid === sid && x.kind === 'result').body;
        assert.deepEqual(result.manifest.results.map((r) => r.status), ['identity_mismatch']);
        assert.deepEqual(result.files, {});
        assert.ok(!laravel.calls.filter((x) => x.sid === sid).some((x) => x.raw.includes('999999990')), 'the portal NIF never leaves the service');
    });

    test('create without the holder identity is refused', async () => {
        const raw = JSON.stringify({ sid: newSid(), portal: 'at', docs: ['at_irs'] });
        const r = await fetch(`${stream.url}/sessions`, { method: 'POST', headers: { [SIGNATURE_HEADER]: signRequest(SECRET, 'POST', '/sessions', raw) }, body: raw });
        assert.equal(r.status, 400);
    });

    /** A second stream server against its own fake Laravel (same mock portal and egress). */
    async function sideServer(laravelOpts, extra) {
        const lv = await startFakeLaravel(laravelOpts);
        const srv = await startStreamServer({
            secret: SECRET,
            callbackBase: lv.url,
            launcher: { launch: async (sid) => { const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch(sid); launched.push(h.pid, h.chromePid); return h; } },
            hosts: mock.hosts,
            allowedOrigins: [ORIGIN],
            log: () => {},
            robotTimeouts: ROBOT_TIMEOUTS,
            ...extra,
        });
        return { lv, srv, close: async () => { await srv.close(); await lv.close(); } };
    }

    test('LOW-4: a slow result delivery is not cut short by the collect timer', async () => {
        // the robot finishes well inside the 6 s collect window; Laravel then takes 7 s to answer the result
        const side = await sideServer({ delay: { result: 7_000 } }, { timeouts: { ...FAST, collect: 6_000 } });
        try {
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await c.phase('done');
            const mine = side.lv.calls.filter((x) => x.sid === sid).map((x) => x.kind);
            assert.ok(mine.includes('result'));
            assert.ok(!mine.includes('failed'), `the collect timer fired after the robot was done: ${mine.join(',')}`);
            assert.ok(!c.phases.some((p) => p.phase === 'ended'));
        } finally {
            await side.close();
        }
    });

    test('LOW-5: every callback is retried until Laravel takes it', async () => {
        const side = await sideServer({ failFirst: { streaming: 1, authenticated: 2 } }, { timeouts: FAST, retryBaseMs: 50 });
        try {
            const sid = newSid();
            assert.equal((await create({ sid, portal: 'at', docs: ['at_irs'] }, { base: side.srv.url })).status, 201);
            const c = client(mintTicket(SECRET, sid, 60, Date.now(), TAB), { base: side.srv.url });
            await c.phase('login');
            await login(c);
            await c.phase('done');
            const of = (kind) => side.lv.calls.filter((x) => x.sid === sid && x.kind === kind).map((x) => x.status);
            await waitFor(() => of('authenticated').length >= 3, 5_000);
            assert.deepEqual(of('streaming'), [503, 200]);
            assert.deepEqual(of('authenticated'), [503, 503, 200]);
            assert.deepEqual(of('result'), [200]);
        } finally {
            await side.close();
        }
    });

    test('the session browser cannot leave the allowlist (even to localhost)', async () => {
        const other = http.createServer((req, res) => res.end('should not be reached'));
        await new Promise((r) => other.listen(0, '127.0.0.1', r));
        const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch('egress-test');
        launched.push(h.pid, h.chromePid);
        const { chromium } = await import('playwright-core');
        const browser = await chromium.connectOverCDP(h.cdp);
        try {
            const page = browser.contexts()[0].pages()[0] || (await browser.contexts()[0].newPage());
            const port = other.address().port;
            const resp = await page.goto(`http://127.0.0.1:${port}/`).catch((e) => e);
            const text = resp instanceof Error ? '' : await page.content();
            assert.ok(!text.includes('should not be reached'));
            assert.ok(egress.denied.some((d) => d.port === port));
            const ok = await page.goto(`${mock.hosts.www}/at/html/index.html`);
            assert.equal(ok.status(), 200, 'the portal hosts pass');
        } finally {
            await browser.close().catch(() => {});
            await h.kill();
            other.close();
        }
    });
});
