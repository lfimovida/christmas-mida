import { test } from 'node:test';
import assert from 'node:assert/strict';
import net from 'node:net';
import dns from 'node:dns';
import dgram from 'node:dgram';
import '../test-support/offline-guard.mjs';

test('offline preflight rejects external TCP and every DNS resolver before network I/O', async () => {
    const socket = new net.Socket();
    try { assert.throws(() => socket.connect({ host: 'synthetic-provider.invalid', port: 443 }), /TCP refused/); }
    finally { socket.destroy(); }
    assert.throws(() => dns.lookup('synthetic-provider.invalid', () => {}), /DNS refused/);
    await assert.rejects(dns.promises.lookup('synthetic-provider.invalid'), /DNS refused/);
    assert.throws(() => dns.resolve4('synthetic-provider.invalid', () => {}), /resolver refused/);
    const udp = dgram.createSocket('udp4');
    assert.throws(() => udp.send(Buffer.from('synthetic'), 53, '192.0.2.1'), /UDP refused/);
    udp.close();
    assert.equal(process.env.MIDA_MEET_INVITES, '0');
});
