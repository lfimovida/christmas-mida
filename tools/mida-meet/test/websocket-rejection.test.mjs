import test from 'node:test';
import assert from 'node:assert/strict';
import net from 'node:net';
import { startWorker } from '../test-support/harness.mjs';

test('invalid WebSocket upgrade receives a complete uncached 401 and an orderly end',async t=>{
    const w=await startWorker();t.after(()=>w.worker.close());
    for(const pathname of ['/ws/avatar?s=missing&t=invalid','/ws/recall?sid=missing&generation=invalid']){
        const reply=await new Promise((resolve,reject)=>{
            const socket=net.connect(w.port,'127.0.0.1');let bytes='';
            socket.setTimeout(2000,()=>socket.destroy(Error('timeout')));
            socket.on('error',reject);socket.on('data',chunk=>bytes+=chunk);
            socket.on('end',()=>resolve(bytes));
            socket.on('connect',()=>socket.write(`GET ${pathname} HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: c3ludGhldGljLXdzLWtleQ==\r\n\r\n`));
        });
        assert.match(reply,/^HTTP\/1\.1 401 Unauthorized\r\n/);
        assert.match(reply,/\r\nContent-Length: 0\r\n/);assert.match(reply,/\r\nCache-Control: no-store\r\n/);
        assert.ok(reply.endsWith('\r\n\r\n'));
    }
});
