import { test } from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { Readable } from 'node:stream';
import * as h from '../test-support/harness.mjs';
import { isPublicAddress, validatedAddresses, pinnedFetch, destinationAllowed, consumeResponse, request, mediaUrlResolvedAllowed } from '../lib/http.js';

const cfg = h.lib.config.config;
const dnsRows = (...addresses) => (_host, options, callback) => { assert.equal(options.all, true); callback(null, addresses.map((address) => ({ address }))); };

test('public-address policy rejects internal, mapped, reserved and mixed DNS answers', async () => {
    for (const ip of ['127.0.0.1', '10.0.0.1', '172.31.0.1', '192.168.1.1', '169.254.169.254',
        '100.100.100.200', '198.18.0.1', '192.0.2.1', '224.0.0.1', '::1', '::ffff:127.0.0.1',
        '::ffff:7f00:1', 'fd00::1', 'fe80::1', '2001:db8::1', '2001::1', '2001:0:1234::1', '2002:7f00:1::1']) {
        assert.equal(isPublicAddress(ip), false, ip);
    }
    assert.equal(isPublicAddress('8.8.8.8'), true);
    assert.equal(isPublicAddress('2606:4700::1111'), true);
    assert.deepEqual(await validatedAddresses('synthetic.test', { lookup: dnsRows('8.8.8.8', '127.0.0.1') }), []);
    assert.deepEqual(await validatedAddresses('synthetic.test', { lookup: dnsRows() }), []);
});

test('callback and media allowlists fail closed and do not constrain join URLs', async () => {
    const before = [cfg.callbackOrigins, cfg.mediaHosts, cfg.allowHttp];
    try {
        cfg.callbackOrigins = []; cfg.mediaHosts = []; cfg.allowHttp = false;
        assert.equal(destinationAllowed('https://synthetic.test/a?token=synthetic'), false);
        assert.ok(h.lib.app.callbackUrlProblem('https://synthetic.test/callback'));
        assert.equal(h.lib.app.urlProblem('https://meet.google.com/synthetic'), null);
        assert.equal(await mediaUrlResolvedAllowed('https://synthetic.test/media'), false);
        cfg.callbackOrigins = ['https://platform.synthetic.test']; cfg.mediaHosts = ['media.synthetic.test'];
        assert.equal(h.lib.app.callbackUrlProblem('https://platform.synthetic.test/api/mida-meet/synthetic'), null);
        assert.ok(h.lib.app.callbackUrlProblem('https://platform.synthetic.test.evil.test/api'));
        assert.equal(destinationAllowed('https://media.synthetic.test:444/media'), false);
        assert.equal(await mediaUrlResolvedAllowed('https://media.synthetic.test/media?signature=synthetic'), true);
        for (const value of ['https://media.synthetic.test.evil.test/media', 'https://sub.media.synthetic.test/media',
            'https://platform.synthetic.test/media', 'https://user:password@media.synthetic.test/media',
            'http://media.synthetic.test/media', 'https://media.synthetic.test:444/media']) {
            assert.equal(await mediaUrlResolvedAllowed(value), false, value);
        }
        assert.equal(await mediaUrlResolvedAllowed('https://media.synthetic.test/media#fragment'), false);
        assert.equal(destinationAllowed('https://media.synthetic.test/media#fragment'), false);
        assert.equal(destinationAllowed('http://127.0.0.1:9'), false);
    } finally { [cfg.callbackOrigins, cfg.mediaHosts, cfg.allowHttp] = before; }
});

test('HTTPS socket lookup reuses the checked addresses and preserves TLS hostname', async () => {
    const before = cfg.mediaHosts; cfg.mediaHosts = ['media.synthetic.test'];
    const previousTls = process.env.NODE_TLS_REJECT_UNAUTHORIZED;
    process.env.NODE_TLS_REJECT_UNAUTHORIZED = '0';
    let lookups = 0, connects = 0;
    try {
        const response = await pinnedFetch('https://media.synthetic.test/recording?signature=synthetic', {}, {
            lookup: (host, options, cb) => { lookups++; dnsRows('8.8.8.8')(host, options, cb); },
            requestImpl: (options, callback) => {
                connects++;
                assert.equal(options.hostname, 'media.synthetic.test');
                assert.equal(options.servername, 'media.synthetic.test');
                assert.equal(options.agent, false);
                assert.equal(options.rejectUnauthorized, true);
                options.lookup('media.synthetic.test', { all: true }, (err, rows) => {
                    assert.equal(err, null); assert.deepEqual(rows, [{ address: '8.8.8.8', family: 4 }]);
                });
                options.lookup('media.synthetic.test', {}, (err, ip, family) => {
                    assert.equal(ip, '8.8.8.8'); assert.equal(family, 4);
                });
                const req = new EventEmitter();
                req.end = () => { const res = Readable.from([Buffer.from('synthetic')]); res.statusCode = 200; res.headers = {}; callback(res); };
                return req;
            },
        });
        assert.equal(await response.text(), 'synthetic');
        assert.equal(lookups, 1); assert.equal(connects, 1);
    } finally {
        cfg.mediaHosts = before;
        if (previousTls === undefined) delete process.env.NODE_TLS_REJECT_UNAUTHORIZED;
        else process.env.NODE_TLS_REJECT_UNAUTHORIZED = previousTls;
    }
});

test('abort during DNS and a forbidden answer cannot start an external socket', async () => {
    const before = cfg.mediaHosts; cfg.mediaHosts = ['media.synthetic.test'];
    let connects = 0;
    try {
        const ctrl = new AbortController();
        await assert.rejects(pinnedFetch('https://media.synthetic.test/a', { signal: ctrl.signal }, {
            lookup: (_host, _options, cb) => { ctrl.abort(); cb(null, [{ address: '8.8.8.8' }]); },
            requestImpl: () => { connects++; },
        }), /aborted/);
        await assert.rejects(pinnedFetch('https://media.synthetic.test/a', {}, {
            lookup: dnsRows('127.0.0.1'), requestImpl: () => { connects++; },
        }), /not allowed/);
        assert.equal(connects, 0);
    } finally { cfg.mediaHosts = before; }
});

test('real loopback transport handles 204, bounded bodies and refuses redirect destinations', async () => {
    const http = await import('node:http');
    let redirected = 0;
    const server = http.createServer((req, res) => {
        if (req.url === '/empty') { res.writeHead(204).end(); return; }
        if (req.url === '/redirect') { res.writeHead(302, { location: '/private' }).end(); return; }
        if (req.url === '/private') redirected++;
        res.end('synthetic');
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    try {
        assert.equal((await request(fetch, base + '/empty')).status, 204);
        await assert.rejects(request(fetch, base + '/redirect'), /redirect/);
        await assert.rejects(request(fetch, base + '/large', {}, { maxBytes: 2 }), /exceeds/);
        assert.equal(redirected, 0);
        await assert.rejects(consumeResponse(fetch, 'http://192.168.1.1/secret', {}, {}, async () => {}), /not allowed/);
    } finally { server.closeAllConnections(); await new Promise((resolve) => server.close(resolve)); }
});
