import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../public/avatar.js', import.meta.url), 'utf8');

function harness({ play = () => Promise.resolve() } = {}) {
    const nodes = new Map();
    const body = { classList: { toggle() {} } };
    for (const id of ['state', 'caption', 'portrait', 'rec']) nodes.set(id, { textContent: '', style: { display: '' }, classList: { toggle() {} } });
    const sent = [];
    let socket;
    const sockets = [];
    const timers = [];
    class FakeAudio {
        constructor(url) { this.url = url; this.currentTime = 0; this.paused = true; this.play = () => { this.paused = false; return play(this); }; }
        pause() { this.paused = true; }
    }
    class FakeWebSocket {
        constructor() { socket = this; sockets.push(this); this.readyState = 1; }
        send(value) { sent.push(JSON.parse(value)); }
    }
    const context = {
        console,
        URLSearchParams,
        URL: { createObjectURL: () => 'blob:test', revokeObjectURL() {} },
        Uint8Array, Blob, WebSocket: FakeWebSocket, Audio: FakeAudio,
        atob: (value) => Buffer.from(value, 'base64').toString('binary'),
        requestAnimationFrame() {},
        setTimeout: (callback) => { timers.push(callback); return timers.length; },
        location: { search: '?mode=2d', protocol: 'http:', host: '127.0.0.1' },
        innerWidth: 1280, innerHeight: 720,
        document: {
            body,
            getElementById: (id) => nodes.get(id),
            createElement: () => ({ getContext: () => null }),
        },
    };
    context.window = context;
    vm.runInNewContext(source, context, { filename: 'avatar.js' });
    return { sent, timers, sockets, nodes, get socket() { return socket; } };
}

test('avatar reports capture separately from mute and clears certainty on disconnection', async () => {
    const h = harness();
    await new Promise(resolve => setImmediate(resolve));
    const message = value => h.socket.onmessage({ data: JSON.stringify(value) });
    message({ type: 'hello', capture: { state: 'awaiting_authorization' } });
    assert.match(h.nodes.get('rec').textContent, /aguardar autorização/);
    message({ type: 'capture', capture: { state: 'capturing', provider_confirmed: false } });
    assert.doesNotMatch(h.nodes.get('rec').textContent, /ativas/);
    message({ type: 'state', state: 'idle', muted: true, capture: { state: 'capturing', provider_confirmed: true } });
    assert.match(h.nodes.get('rec').textContent, /ativas/);
    h.socket.onclose({ code: 1006 });
    assert.match(h.nodes.get('rec').textContent, /por confirmar/);
});

const speak = (id = 'a1') => ({ type: 'speak', id, audio: Buffer.from('synthetic').toString('base64'), text: 'olá', visemes: [] });

test('muting interrupts current playback and refuses subsequent speech', async () => {
    const h = harness();
    await new Promise((resolve) => setImmediate(resolve));
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('a1') }) });
    h.socket.onmessage({ data: JSON.stringify({ type: 'state', muted: true, state: 'listening' }) });
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('a2') }) });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(h.sent.filter((m) => m.type === 'ended').map(({ id, outcome }) => ({ id, outcome })), [
        { id: 'a1', outcome: 'interrupted' },
        { id: 'a2', outcome: 'refused' },
    ]);
});

test('a stale play rejection cannot interrupt newer playback', async () => {
    let rejectFirst;
    let plays = 0;
    const h = harness({ play: () => plays++ === 0
        ? new Promise((resolve, reject) => { rejectFirst = reject; })
        : Promise.resolve() });
    await new Promise((resolve) => setImmediate(resolve));
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('old') }) });
    h.socket.onmessage({ data: JSON.stringify({ type: 'stop' }) });
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('new') }) });
    rejectFirst(new Error('late refusal'));
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(h.sent.filter((m) => m.type === 'ended').map(({ id, outcome }) => ({ id, outcome })), [
        { id: 'old', outcome: 'interrupted' },
    ]);
});

test('meeting-ended websocket close stops speech without reconnecting', async () => {
    const h = harness();
    await new Promise((resolve) => setImmediate(resolve));
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('a1') }) });
    h.socket.onclose({ code: 1000, reason: 'meeting ended' });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(h.sent.filter((m) => m.type === 'ended').map(({ id, outcome }) => ({ id, outcome })), [
        { id: 'a1', outcome: 'interrupted' },
    ]);
});

test('natural media end reports completed, while media error reports failed', async () => {
    let audio;
    const h = harness({ play: (value) => { audio = value; return Promise.resolve(); } });
    await new Promise((resolve) => setImmediate(resolve));
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('done') }) });
    await new Promise((resolve) => setImmediate(resolve));
    audio.onended();
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('error') }) });
    await new Promise((resolve) => setImmediate(resolve));
    audio.onerror();
    assert.deepEqual(h.sent.filter((m) => m.type === 'ended').map(({ id, outcome }) => ({ id, outcome })), [
        { id: 'done', outcome: 'completed' },
        { id: 'error', outcome: 'failed' },
    ]);
});

test('playback refusal reports refused and releases the current item', async () => {
    const h = harness({ play: () => Promise.reject(new Error('autoplay blocked')) });
    await new Promise((resolve) => setImmediate(resolve));
    h.socket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('blocked') }) });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(h.sent.filter((m) => m.type === 'ended').map(({ id, outcome }) => ({ id, outcome })), [
        { id: 'blocked', outcome: 'refused' },
    ]);
});

test('transient disconnect reconnects and ignores stale socket events', async () => {
    const h = harness();
    await new Promise((resolve) => setImmediate(resolve));
    const oldSocket = h.socket;
    oldSocket.onclose({ code: 1006, reason: '' });
    assert.equal(h.timers.length, 1);
    h.timers.shift()();
    const newSocket = h.socket;
    assert.notEqual(newSocket, oldSocket);
    oldSocket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('stale') }) });
    newSocket.onmessage({ data: JSON.stringify({ type: 'speak', ...speak('current') }) });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(h.sent.some((m) => m.id === 'stale'), false);
});
