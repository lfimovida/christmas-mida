// LF-1560 (fatia 2) — the stream service's pure parts.
import assert from 'node:assert/strict';
import http from 'node:http';
import net from 'node:net';
import { describe, test } from 'node:test';
import { isAllowed, startEgressProxy } from '../lib/stream/egress.mjs';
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
