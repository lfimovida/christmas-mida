// LF-100690 (security audit #57): nothing a client can send before its ticket may
// take the stream service down. The real server runs in its own process (a fresh one
// per test), so a crash shows up as a dead process, not as a crash of this test runner.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import net from 'node:net';
import path from 'node:path';
import { afterEach, beforeEach, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const serverModule = path.join(here, '..', 'lib', 'stream', 'server.mjs');

// The child starts the real server with a launcher that never runs (no session is
// ever created here) and prints its port and every log event.
const child = `
const { startStreamServer } = await import(${JSON.stringify(serverModule)});
const s = await startStreamServer({
    secret: 'x'.repeat(40),
    callbackBase: 'http://127.0.0.1:9',
    launcher: { launch: async () => { throw new Error('not in this test'); } },
    log: (event) => process.stdout.write('LOG ' + event + '\\n'),
});
process.stdout.write('PORT ' + s.port + '\\n');
`;

/** One server process; its state lives on the object, so a late `exit` of another test's process cannot touch it. */
function startServer() {
    const srv = { exited: null, output: '', port: 0 };
    srv.proc = spawn(process.execPath, ['--input-type=module', '-e', child], { stdio: ['ignore', 'pipe', 'pipe'] });
    srv.proc.stderr.on('data', (d) => { srv.output += d; });
    srv.proc.on('exit', (code, signal) => { srv.exited = { code, signal }; });
    return new Promise((resolve, reject) => {
        const t = setTimeout(() => { srv.proc.kill('SIGKILL'); reject(new Error(`server did not start: ${srv.output}`)); }, 10_000);
        srv.proc.stdout.on('data', (d) => {
            srv.output += d;
            const m = /PORT (\d+)/.exec(srv.output);
            if (m && !srv.port) { clearTimeout(t); srv.port = Number(m[1]); resolve(srv); }
        });
    });
}

let srv;
beforeEach(async () => { srv = await startServer(); });
afterEach(() => { if (!srv.exited) srv.proc.kill('SIGKILL'); });

const handshake = (target) => `GET ${target} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n`
    + 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n';

/** Writes `first`, then (after the first answer) `then`; resolves with what came back when the socket closes (3 s at most). */
function raw(first, then) {
    return new Promise((resolve) => {
        const sock = net.connect(srv.port, '127.0.0.1');
        let got = '';
        let sent = false;
        const t = setTimeout(() => { sock.destroy(); resolve(got); }, 3_000);
        sock.on('error', () => {});
        sock.on('data', (d) => {
            got += d.toString('latin1');
            if (then && !sent) { sent = true; sock.write(then); }
        });
        sock.on('close', () => { clearTimeout(t); resolve(got); });
        sock.write(first);
    });
}

async function assertStillServing() {
    await new Promise((r) => setTimeout(r, 300));
    assert.equal(srv.exited, null, `the stream service died: ${JSON.stringify(srv.exited)}\n${srv.output}`);
    const r = await fetch(`http://127.0.0.1:${srv.port}/healthz`);
    assert.equal(r.status, 200);
    assert.deepEqual(await r.json(), { ok: true, sessions: 0 });
}

describe('LF-100690: requests without a ticket cannot take the stream service down', () => {
    test('an upgrade whose target is not a valid URL is refused with 400', async () => {
        const answer = await raw(handshake('http://['));
        await assertStillServing();
        assert.match(answer, /^HTTP\/1\.1 400 /);
    });

    test('a plain HTTP request whose target is not a valid URL is refused with 400', async () => {
        const answer = await raw('GET http://[ HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n');
        await assertStillServing();
        assert.match(answer, /^HTTP\/1\.1 400 /);
    });

    test('a first frame above the size limit, before any ticket, only closes that connection', async () => {
        // a masked text frame announcing 100000 bytes (maxPayload is 4096)
        const big = Buffer.from([0x81, 0xff, 0, 0, 0, 0, 0, 1, 0x86, 0xa0, 1, 2, 3, 4]);
        const answer = await raw(handshake('/ws'), big);
        await assertStillServing();
        assert.match(answer, /^HTTP\/1\.1 101 /);
        assert.match(srv.output, /LOG ws_error/);
    });

    test('a reset right after a refused upgrade leaves the service up', async () => {
        // the socket is already handed to the `upgrade` handler, where Node's own
        // error listener is gone: the reset lands on the handler's socket
        for (let i = 0; i < 3 && !srv.exited; i++) {
            await new Promise((resolve) => {
                const sock = net.connect(srv.port, '127.0.0.1', () => {
                    sock.write(handshake('http://['));
                    setTimeout(() => { sock.resetAndDestroy(); resolve(); }, 5);
                });
                sock.on('error', resolve); // refused: the service is already gone
            });
        }
        await assertStillServing();
    });

    test('a hello whose ticket is an object is refused, service up', async () => {
        // {"toString":1}: String() on it throws, inside the message listener
        const hello = Buffer.from('{"type":"hello","ticket":{"toString":1}}');
        const frame = Buffer.concat([Buffer.from([0x81, 0x80 | hello.length, 0, 0, 0, 0]), hello]);
        const answer = await raw(handshake('/ws'), frame);
        await assertStillServing();
        assert.match(answer, /^HTTP\/1\.1 101 /);
    });

    test('a well-formed first message that is not a ticket is still refused (4401), service up', async () => {
        const hello = Buffer.from('{"type":"nope"}');
        const frame = Buffer.concat([Buffer.from([0x81, 0x80 | hello.length, 0, 0, 0, 0]), hello]);
        const answer = await raw(handshake('/ws'), frame);
        await assertStillServing();
        assert.match(answer, /^HTTP\/1\.1 101 /);
        assert.ok(answer.includes('ticket'), 'closed with the ticket reason');
    });
});
