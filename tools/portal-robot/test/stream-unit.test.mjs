// LF-1560 (fatia 2) — the stream service's pure parts.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { isAllowed, isInternalAddress, resolveAllowed, startEgressProxy } from '../lib/stream/egress.mjs';
import { INSTANCE_LABEL, SESSION_LABEL, chromeArgs, dockerRunArgs, findChrome, reapOrphanContainers, reapOrphans } from '../lib/stream/launcher.mjs';
import { MAX_TEXT, parseMessage, toCdp } from '../lib/stream/input.mjs';
import { loginStartUrl, looksAuthenticated } from '../lib/stream/session.mjs';
import { mintTicket, signRequest, verifyRequest, verifyTicket } from '../lib/stream/sign.mjs';
import { resolveHosts } from '../lib/hosts.mjs';

const SECRET = 'test-secret-0123456789-0123456789-abcdef';

describe('input → CDP', () => {
    test('mouse is scaled to the 1280×800 viewport', () => {
        assert.deepEqual(toCdp({ t: 'm', a: 'down', x: 0.5, y: 1, b: 'left', c: 2 }), [
            ['Input.dispatchMouseEvent', { type: 'mousePressed', x: 640, y: 799, button: 'left', clickCount: 2 }],
        ]);
        assert.equal(toCdp({ t: 'm', a: 'move', x: 0, y: 0 })[0][1].button, 'none');
    });
    test('out of range, unknown types and unknown keys are dropped', () => {
        for (const m of [null, [], 'x', {}, { t: 'm', a: 'down', x: 2, y: 0 }, { t: 'm', a: 'drag', x: 0, y: 0 }, { t: 'k', a: 'down', k: 'F12' }, { t: 'k', a: 'down', k: 'a' }, { t: 'k', a: 'down', k: '__proto__' }, { t: 'eval', s: '1' }]) {
            assert.equal(toCdp(m), null, JSON.stringify(m));
        }
    });
    test('text becomes one key press per character; control characters and long text are dropped', () => {
        const cmds = toCdp({ t: 'x', s: 'ab' });
        assert.equal(cmds.length, 4);
        assert.deepEqual(cmds[0], ['Input.dispatchKeyEvent', { type: 'keyDown', key: 'a', text: 'a', unmodifiedText: 'a' }]);
        assert.equal(toCdp({ t: 'x', s: 'a\nb' }), null);
        assert.equal(toCdp({ t: 'x', s: 'a'.repeat(MAX_TEXT + 1) }), null);
        assert.equal(toCdp({ t: 'x', s: '' }), null);
    });
    test('Enter carries its text (form submit); Tab is a raw key, Shift+Tab has the modifier', () => {
        assert.equal(toCdp({ t: 'k', a: 'down', k: 'Enter' })[0][1].text, '\r');
        const tab = toCdp({ t: 'k', a: 'down', k: 'Tab', s: true })[0][1];
        assert.equal(tab.type, 'rawKeyDown');
        assert.equal(tab.modifiers, 8);
    });
    test('parseMessage refuses oversized frames and junk', () => {
        assert.equal(parseMessage('x'.repeat(3000)), null);
        assert.equal(parseMessage('{nope'), null);
        assert.deepEqual(parseMessage('{"t":"m"}'), { t: 'm' });
    });
});

describe('signatures and tickets', () => {
    test('request signature binds method, path and body, and expires', () => {
        const h = signRequest(SECRET, 'POST', '/sessions', '{"a":1}');
        assert.ok(verifyRequest(SECRET, h, 'POST', '/sessions', '{"a":1}'));
        assert.ok(!verifyRequest(SECRET, h, 'POST', '/sessions', '{"a":2}'));
        assert.ok(!verifyRequest(SECRET, h, 'DELETE', '/sessions', '{"a":1}'));
        assert.ok(!verifyRequest(SECRET, h, 'POST', '/other', '{"a":1}'));
        assert.ok(!verifyRequest('another-secret-another-secret-xx', h, 'POST', '/sessions', '{"a":1}'));
        const old = signRequest(SECRET, 'POST', '/sessions', '', Date.now() - 301_000);
        assert.ok(!verifyRequest(SECRET, old, 'POST', '/sessions', ''));
        assert.ok(!verifyRequest(SECRET, 'garbage', 'POST', '/sessions', ''));
    });
    test('the same bytes as the platform (App\\Services\\PortalRobot\\PortalRobotSigner; vectors made with PHP)', () => {
        const S = 'contract-secret-0123456789-0123456789-ab';
        const path = '/internal/portal-robot/sessions/abc/result';
        const php = 't=1900000000,v1=394dc3a5442e7dc07aa35e3b76483cbd89dc948c47769b588aa59c421fa101aa';
        assert.equal(signRequest(S, 'POST', path, '{"a":1}', 1_900_000_000_000), php);
        assert.ok(verifyRequest(S, php, 'POST', path, '{"a":1}', 1_900_000_000_000));
        const phpTicket =
            'eyJzaWQiOiIwYjBjM2E1Mi0xMTExLTQyMjItODMzMy05NDQ0NDU1NTU2NjYiLCJleHAiOjQxMDI0NDQ4MDAsIm4iOiIwMDExMjIzMzQ0NTU2Njc3ODg5OWFhYmIifQ.bb9109cc8c882ba79a5953a3ea306edb0c5354c7d7cce10e7e0583c3c5c1c38b';
        assert.deepEqual(verifyTicket(S, phpTicket), { sid: '0b0c3a52-1111-4222-8333-944445555666', exp: 4102444800, n: '00112233445566778899aabb' });
    });
    test('tickets: valid, tampered, expired', () => {
        const t = mintTicket(SECRET, 'sid-0123456789abcdef', 60);
        assert.equal(verifyTicket(SECRET, t).sid, 'sid-0123456789abcdef');
        const [p, s] = t.split('.');
        assert.equal(verifyTicket(SECRET, `${p}x.${s}`), null);
        assert.equal(verifyTicket(SECRET, mintTicket(SECRET, 'sid-0123456789abcdef', -5)), null);
        assert.equal(verifyTicket(SECRET, 'a.b.c'), null);
    });
});

describe('login detection', () => {
    const hosts = resolveHosts();
    test('AT: the login pages and the public logout page are not "logged in"', () => {
        assert.ok(!looksAuthenticated(loginStartUrl('at', hosts), 'at', hosts));
        assert.ok(!looksAuthenticated('https://www.acesso.gov.pt/v2/checkStatus?x=1', 'at', hosts));
        assert.ok(!looksAuthenticated('https://www.portaldasfinancas.gov.pt/at/html/index.html', 'at', hosts));
        assert.ok(!looksAuthenticated('https://evil.example/geral/dashboard', 'at', hosts));
        assert.ok(looksAuthenticated('https://sitfiscal.portaldasfinancas.gov.pt/geral/dashboard', 'at', hosts));
    });
    test('SS: CAS login and logout are not "logged in"', () => {
        assert.ok(!looksAuthenticated('https://app.seg-social.pt/sso/login?service=x', 'ss', hosts));
        assert.ok(!looksAuthenticated('https://www.seg-social.pt/ptss/caslogout', 'ss', hosts));
        assert.ok(looksAuthenticated('https://www.seg-social.pt/ptss/pssd/home', 'ss', hosts));
    });
});

describe('egress allowlist', () => {
    const allow = ['.portaldasfinancas.gov.pt', 'www.acesso.gov.pt', '127.0.0.1:4555'];
    test('rules', () => {
        assert.ok(isAllowed('irs.portaldasfinancas.gov.pt', 443, allow));
        assert.ok(isAllowed('portaldasfinancas.gov.pt', 443, allow));
        assert.ok(!isAllowed('irs.portaldasfinancas.gov.pt', 80, allow), 'only 443 without an explicit port');
        assert.ok(!isAllowed('portaldasfinancas.gov.pt.evil.example', 443, allow));
        assert.ok(!isAllowed('evilportaldasfinancas.gov.pt', 443, allow));
        assert.ok(!isAllowed('acesso.gov.pt', 443, allow));
        assert.ok(isAllowed('127.0.0.1', 4555, allow));
        assert.ok(!isAllowed('127.0.0.1', 4556, allow));
        assert.ok(!isAllowed('10.0.0.1', 443, ['.0.0.1']), 'IP literals never match a suffix');
    });

    test('the proxy refuses a host off the list (HTTP and CONNECT) and passes one on it', async () => {
        const target = http.createServer((req, res) => res.end('ok'));
        await new Promise((r) => target.listen(0, '127.0.0.1', r));
        const port = target.address().port;
        const proxy = await startEgressProxy({ allow: [`127.0.0.1:${port}`] });
        try {
            const viaProxy = (url) =>
                new Promise((resolve, reject) => {
                    http.get({ host: '127.0.0.1', port: proxy.port, path: url }, (res) => {
                        let b = '';
                        res.on('data', (c) => (b += c));
                        res.on('end', () => resolve({ status: res.statusCode, body: b }));
                    }).on('error', reject);
                });
            assert.deepEqual(await viaProxy(`http://127.0.0.1:${port}/`), { status: 200, body: 'ok' });
            assert.equal((await viaProxy('http://example.com/')).status, 403);
            assert.equal((await viaProxy(`http://127.0.0.1:${port + 1}/`)).status, 403);
            const connect = (hostPort) =>
                new Promise((resolve) => {
                    const s = net.connect(proxy.port, '127.0.0.1', () => s.write(`CONNECT ${hostPort} HTTP/1.1\r\nHost: ${hostPort}\r\n\r\n`));
                    s.once('data', (d) => {
                        resolve(String(d).split('\r\n')[0]);
                        s.destroy();
                    });
                });
            assert.match(await connect('example.com:443'), / 403 /);
            assert.match(await connect(`127.0.0.1:${port}`), / 200 /);
            assert.deepEqual(proxy.denied.map((d) => d.host), ['example.com', '127.0.0.1', 'example.com']);
        } finally {
            await proxy.close();
            target.close();
        }
    });
});

describe('LOW-9: no internal address behind an allowed name', () => {
    test('internal ranges', () => {
        for (const ip of ['127.0.0.1', '10.1.2.3', '172.20.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1'])
            assert.ok(isInternalAddress(ip), ip);
        for (const ip of ['193.137.1.1', '8.8.8.8', '2001:4860:4860::8888']) assert.ok(!isInternalAddress(ip), ip);
    });

    test('a listed name that resolves inside is refused; outside it connects to the address it checked', async () => {
        const fake = (map) => async (h) => map[h].map((address) => ({ address, family: net.isIP(address) }));
        assert.equal(await resolveAllowed('www.acesso.gov.pt', fake({ 'www.acesso.gov.pt': ['169.254.169.254'] })), null);
        assert.equal(await resolveAllowed('www.acesso.gov.pt', fake({ 'www.acesso.gov.pt': ['193.137.1.1', '10.0.0.5'] })), null, 'any internal answer refuses');
        assert.equal(await resolveAllowed('www.acesso.gov.pt', fake({ 'www.acesso.gov.pt': ['193.137.1.1'] })), '193.137.1.1');
        assert.equal(await resolveAllowed('nowhere.invalid', async () => { throw new Error('ENOTFOUND'); }), null);
        assert.equal(await resolveAllowed('127.0.0.1'), '127.0.0.1', 'an exactly listed literal stays (the tests\' mocks)');
    });

    test('the proxy: "localhost:<port>" on the list still does not reach localhost', async () => {
        const target = http.createServer((req, res) => res.end('reached'));
        await new Promise((r) => target.listen(0, '127.0.0.1', r));
        const port = target.address().port;
        const proxy = await startEgressProxy({ allow: [`localhost:${port}`] });
        try {
            const status = await new Promise((resolve, reject) => {
                http.get({ host: '127.0.0.1', port: proxy.port, path: `http://localhost:${port}/` }, (res) => {
                    res.resume();
                    resolve(res.statusCode);
                }).on('error', reject);
            });
            assert.equal(status, 403);
            const line = await new Promise((resolve) => {
                const sock = net.connect(proxy.port, '127.0.0.1', () => sock.write(`CONNECT localhost:${port} HTTP/1.1\r\nHost: localhost\r\n\r\n`));
                sock.once('data', (d) => {
                    resolve(String(d).split('\r\n')[0]);
                    sock.destroy();
                });
            });
            assert.match(line, / 403 /);
        } finally {
            await proxy.close();
            target.close();
        }
    });
});

describe('MED-3: the session browser does not outlive the service', () => {
    test('CDP never on every interface; the docker shape is labelled, capped and stops fast', () => {
        assert.throws(() => chromeArgs({ profileDir: '/p', proxyUrl: 'http://x:1', debugAddress: '0.0.0.0' }));
        const args = dockerRunArgs({ name: 'n', network: 'net', image: 'img', proxyUrl: 'http://proxy:3128', memory: '768m', cpus: '1', maxSeconds: 900 });
        const joined = args.join(' ');
        assert.ok(!joined.includes('0.0.0.0'));
        // LF-100608: Chromium's DevTools stays on loopback; socat exposes it on the container's IPv4 only
        assert.ok(args.includes('--remote-debugging-address=127.0.0.1'));
        assert.ok(joined.includes('socat TCP-LISTEN:9222,bind="$ip"'));
        assert.ok(joined.includes('grep -m1 -E "^[0-9]+(\\.[0-9]+){3}$"'), 'the IPv4 of the container, not the IPv6 hostname -i lists first');
        // Chromium's sandbox cannot start with every capability dropped: the container is the sandbox
        assert.ok(args.includes('--no-sandbox'));
        assert.ok(args.includes('ALL') && args.includes('no-new-privileges') && args.includes('--read-only'));
        assert.equal(args[args.indexOf('--label') + 1], SESSION_LABEL);
        assert.equal(args[args.indexOf('--stop-timeout') + 1], '5');
        assert.ok(joined.includes('exec timeout -s KILL'));
        assert.equal(args[args.indexOf('/usr/bin/chromium') - 1], '900');
    });

    test('the docker launcher reaches Chrome by the container IP, never by its name (Chrome refuses a non-IP Host)', async () => {
        // a fake `docker`: run/rm succeed, inspect prints the container's address on the network
        const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'lf1560-fake-docker-'));
        const bin = path.join(dir, 'docker');
        fs.writeFileSync(bin, '#!/bin/sh\nif [ "$1" = "inspect" ]; then echo "172.18.0.5"; fi\nexit 0\n', { mode: 0o755 });
        // Chrome's DevTools: 200 only for an IP or localhost Host, the 500 it really answers otherwise
        const seen = [];
        const realFetch = globalThis.fetch;
        globalThis.fetch = async (url) => {
            const host = new URL(url).hostname;
            seen.push(host);
            if (!/^(\d{1,3}(\.\d{1,3}){3}|localhost)$/.test(host)) return new Response('Host header is specified and is not an IP address or localhost.', { status: 500 });
            return new Response(JSON.stringify({ webSocketDebuggerUrl: 'ws://127.0.0.1:9222/devtools/browser/abc' }), { status: 200 });
        };
        try {
            const { DockerLauncher } = await import('../lib/stream/launcher.mjs');
            const launcher = new DockerLauncher({ image: 'img', network: 'lf1560-net', proxyUrl: 'http://proxy:3128', docker: bin });
            const h = await launcher.launch('sid-1234567890abcdef');
            assert.equal(h.cdp, 'ws://172.18.0.5:9222/devtools/browser/abc');
            assert.ok(seen.length > 0 && seen.every((s) => s === '172.18.0.5'), `DevTools reached as ${seen.join(', ')}`);
            await h.kill();
        } finally {
            globalThis.fetch = realFetch;
            fs.rmSync(dir, { recursive: true, force: true });
        }
    });

    test('R2-1: the container reaper keeps another instance\'s live sessions (rolling deploy)', async () => {
        const args = dockerRunArgs({ name: 'n', network: 'net', image: 'img', proxyUrl: 'http://p:1', memory: '1g', cpus: '1', maxSeconds: 900, instance: 'svc-new' });
        assert.ok(args.includes(`${INSTANCE_LABEL}=svc-new`));
        const now = Date.parse('2026-10-31T10:00:00Z');
        const calls = [];
        const run = async (bin, a) => {
            calls.push(a);
            if (a[0] === 'ps') {
                return {
                    stdout: [
                        'aaaaaaaaaaaa\tsvc-new\t2026-10-31 09:59:00 +0000 UTC', // this instance, previous run: orphan
                        'bbbbbbbbbbbb\tsvc-old\t2026-10-31 09:58:00 +0000 UTC', // the old instance, live: kept
                        'cccccccccccc\tsvc-old\t2026-10-31 09:30:00 +0000 UTC', // past 900 s + 60: stuck
                        'dddddddddddd\t\t2026-10-31 09:59:30 +0000 UTC', // no instance label, young: kept
                    ].join('\n'),
                };
            }
            return { stdout: '' };
        };
        const n = await reapOrphanContainers({ instance: 'svc-new', maxSeconds: 900, now, run });
        assert.equal(n, 2);
        assert.deepEqual(calls.at(-1), ['rm', '-fv', 'aaaaaaaaaaaa', 'cccccccccccc']);
        // a third instance: only the stuck one goes
        assert.equal(await reapOrphanContainers({ instance: 'svc-third', maxSeconds: 900, now, run }), 1);
        assert.deepEqual(calls.at(-1), ['rm', '-fv', 'cccccccccccc']);
    });

    test('reapOrphans removes what a dead service left and nothing of a live one', () => {
        const root = fs.mkdtempSync(path.join(os.tmpdir(), 'reap-test-'));
        try {
            const deadPid = spawnSync('true').pid;
            for (const n of [`lf1560-session-${deadPid}-a`, `lf1560-out-${deadPid}-b`, `lf1560-session-${process.pid}-c`, `lf1560-session-1-d`, 'other']) fs.mkdirSync(path.join(root, n));
            const r = reapOrphans(root);
            assert.equal(r.removed, 2);
            assert.deepEqual(fs.readdirSync(root).sort(), ['lf1560-session-1-d', `lf1560-session-${process.pid}-c`, 'other'].sort());
        } finally {
            fs.rmSync(root, { recursive: true, force: true });
        }
    });

    test('SIGKILL the service: Chrome and its profile are gone', { skip: findChrome() ? false : 'no Chrome installed', timeout: 60_000 }, async () => {
        const fixture = path.join(path.dirname(fileURLToPath(import.meta.url)), 'kill-child.mjs');
        const child = spawn(process.execPath, [fixture], { stdio: ['ignore', 'pipe', 'inherit'] });
        const info = await new Promise((resolve, reject) => {
            let buf = '';
            child.stdout.on('data', (c) => {
                buf += c;
                if (buf.includes('\n')) resolve(JSON.parse(buf.split('\n')[0]));
            });
            child.on('exit', () => reject(new Error('fixture exited')));
        });
        const alive = (pid) => {
            try {
                process.kill(pid, 0);
                return true;
            } catch {
                return false;
            }
        };
        assert.ok(info.chromePid && alive(info.chromePid), 'chrome is running');
        assert.ok(fs.existsSync(info.profileDir));
        child.kill('SIGKILL');
        const deadline = Date.now() + 15_000;
        while ((alive(info.chromePid) || alive(info.pid) || fs.existsSync(info.profileDir)) && Date.now() < deadline) await new Promise((r) => setTimeout(r, 200));
        try {
            assert.ok(!alive(info.chromePid), 'chrome died with the service');
            assert.ok(!alive(info.pid), 'the watchdog is gone');
            assert.ok(!fs.existsSync(info.profileDir), 'the profile was deleted');
            // nothing on the box still runs with that profile
            const left = fs.readdirSync('/proc').filter((n) => /^\d+$/.test(n)).filter((n) => {
                try {
                    return fs.readFileSync(`/proc/${n}/cmdline`, 'utf8').includes(info.profileDir);
                } catch {
                    return false;
                }
            });
            assert.deepEqual(left, []);
        } finally {
            for (const pid of [info.chromePid, info.pid]) if (alive(pid)) process.kill(pid, 'SIGKILL');
        }
    });
});
