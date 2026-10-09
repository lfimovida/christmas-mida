// Callback outbox: retry with backoff, strict order, persisted across a restart, nothing lost.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import * as h from '../test-support/harness.mjs';

const { Outbox } = h.lib.outbox;
const cfg = () => h.lib.config.config.callbacks;
let n = 0;
const nextSid = () => `outboxtest${String(++n).padStart(4, '0')}`;

test('failed deliveries are retried with backoff until the platform accepts them, in order, once each', async () => {
    const platform = await h.fakePlatform({ failFirst: 3, status: 503 });
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-1', url: platform.base + '/cb', token: 'cb-token', cfg: cfg() });
    for (let i = 1; i <= 5; i++) ob.event({ kind: 'transcript', speaker: 'Ana', text: `linha ${i}` });
    ob.send('state', { status: 'live' });
    ob.event({ kind: 'transcript', text: 'linha 6' });
    const t0 = Date.now();
    await ob.drained();
    assert.equal(ob.pending(), 0);
    assert.ok(Date.now() - t0 >= 20 + 40 + 80 - 10, 'exponential backoff between the 3 failures');
    assert.equal(platform.attempts.length, 6); // 3 failed + 3 delivered
    // The failing first item was retried with the same delivery id.
    assert.deepEqual(platform.attempts.slice(0, 4).map((a) => a.delivery), ['u-1:1', 'u-1:1', 'u-1:1', 'u-1:1']);
    assert.deepEqual(platform.received.map((r) => r.path), ['/cb/events', '/cb/state', '/cb/events']);
    const texts = platform.received.filter((r) => r.path === '/cb/events').flatMap((r) => r.body.events.map((e) => e.text));
    assert.deepEqual(texts, ['linha 1', 'linha 2', 'linha 3', 'linha 4', 'linha 5', 'linha 6']);
    assert.ok(platform.received.every((r) => r.auth === 'Bearer cb-token' && r.body.uuid === 'u-1'));
    ob.stop();
    await platform.close();
});

test('the outbox survives a restart: undelivered items are sent by the next process', async () => {
    const sid = nextSid();
    // Platform down: nothing listens on this port.
    const dead = await h.fakePlatform();
    const deadUrl = dead.base + '/cb';
    await dead.close();
    const ob1 = new Outbox({ sid, uuid: 'u-2', url: deadUrl, token: 't', cfg: cfg() });
    ob1.event({ kind: 'transcript', text: 'antes do crash 1' });
    ob1.event({ kind: 'decision', text: 'antes do crash 2' });
    ob1.send('minutes', { minutes_text: '# Ata' });
    await h.sleep(150); // a few failed attempts
    ob1.stop(); // "crash"
    const onDisk = JSON.parse(fs.readFileSync(h.lib.store.file(sid, 'outbox.json'), 'utf8'));
    assert.equal(onDisk.items.length, 2);
    assert.ok(onDisk.items[0].attempts >= 1);

    const platform = await h.fakePlatform();
    const ob2 = new Outbox({ sid, uuid: 'u-2', url: platform.base + '/cb', token: 't', cfg: cfg() });
    await ob2.drained();
    assert.deepEqual(platform.received.map((r) => r.path), ['/cb/events', '/cb/minutes']);
    assert.deepEqual(platform.received[0].body.events.map((e) => [e.seq, e.text]), [[1, 'antes do crash 1'], [2, 'antes do crash 2']]);
    ob2.event({ kind: 'transcript', text: 'depois' });
    await ob2.drained();
    assert.equal(platform.received.at(-1).body.events[0].seq, 3, 'seq continues after the restart');
    ob2.stop();
    await platform.close();
});

test('409 counts as delivered (duplicate) and 410 drops the item', async () => {
    for (const status of [409, 410]) {
        const platform = await h.fakePlatform({ failFirst: 1, status });
        const ob = new Outbox({ sid: nextSid(), uuid: 'u-3', url: platform.base, token: 't', cfg: cfg() });
        ob.send('state', { status: 'live' });
        await ob.drained();
        assert.equal(platform.attempts.length, 1, `status ${status}`);
        ob.stop();
        await platform.close();
    }
});

test('a payload the platform keeps rejecting (4xx) is dropped after 3 attempts, reported, and the queue moves on', async () => {
    const platform = await h.fakePlatform({ failFirst: 3, status: 422 });
    const drops = [];
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-4', url: platform.base, token: 't', cfg: cfg(), onDrop: (item, reason) => drops.push([item.type, reason]) });
    ob.send('state', { status: 'poison' });
    ob.send('minutes', { minutes_text: '# Ata' });
    await ob.drained();
    assert.equal(platform.attempts.filter((a) => a.path === '/state').length, 3);
    assert.deepEqual(platform.received.map((r) => r.path), ['/minutes'], 'the next item is delivered');
    assert.equal(drops.length, 1);
    assert.match(drops[0][1], /rejected it 3 times \(HTTP 422\)/);
    ob.stop();
    await platform.close();
});

test('408/429/5xx keep retrying with backoff; after the give-up window the item is dropped and reported', async () => {
    for (const status of [408, 429, 503]) {
        const platform = await h.fakePlatform({ failFirst: 4, status });
        const ob = new Outbox({ sid: nextSid(), uuid: 'u-7', url: platform.base, token: 't', cfg: cfg() });
        ob.send('state', { status: 'live' });
        await ob.drained();
        assert.equal(platform.attempts.length, 5, `${status} is retried past 3 attempts`);
        assert.equal(platform.received.length, 1);
        ob.stop();
        await platform.close();
    }
    const platform = await h.fakePlatform({ failFirst: 1000, status: 503 });
    const drops = [];
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-8', url: platform.base, token: 't', cfg: { ...cfg(), giveUpMs: 150 }, onDrop: (item, reason) => drops.push(reason) });
    ob.send('state', { status: 'live' });
    await ob.drained();
    assert.equal(ob.pending(), 0);
    assert.match(drops[0], /undeliverable .*HTTP 503/);
    assert.equal(cfg().giveUpMs, 6 * 60 * 60 * 1000, 'default give-up window is 6 h');
    ob.stop();
    await platform.close();
});

test('401/403/404 are not poison: retried past 3 attempts under the give-up window', async () => {
    for (const status of [401, 403, 404]) {
        const platform = await h.fakePlatform({ failFirst: 5, status });
        const drops = [];
        const ob = new Outbox({ sid: nextSid(), uuid: 'u-11', url: platform.base, token: 't', cfg: cfg(), onDrop: (_i, r) => drops.push(r) });
        ob.event({ kind: 'transcript', text: 'não se perde' });
        await ob.drained();
        assert.equal(platform.attempts.length, 6, `${status}`);
        assert.equal(platform.received.length, 1);
        assert.equal(drops.length, 0);
        ob.stop();
        await platform.close();
    }
});

test('minutes survive a 422 storm on the events ahead of them: poison events dropped, minutes delivered', async () => {
    let minutesFails = 4;
    const platform = await h.fakePlatform({
        failWhen: (rec) => (rec.path === '/events' ? 422 : rec.path === '/minutes' && minutesFails-- > 0 ? 422 : 0),
    });
    const drops = [];
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-12', url: platform.base, token: 't', cfg: { ...cfg(), maxBatch: 1 }, onDrop: (i) => drops.push(i.type) });
    for (let i = 0; i < 3; i++) ob.event({ kind: 'transcript', text: `veneno ${i}` });
    ob.send('minutes', { minutes_text: '# Ata' });
    ob.send('state', { status: 'ended' });
    await ob.drained();
    assert.deepEqual(platform.received.map((r) => r.path), ['/minutes', '/state']);
    assert.equal(platform.attempts.filter((a) => a.path === '/minutes').length, 5, 'minutes retried past 3 attempts');
    assert.deepEqual(drops, ['events', 'events', 'events']);
    ob.stop();
    await platform.close();
});

test('a drop notice that itself cannot be delivered is only logged (no notice loop)', async () => {
    const platform = await h.fakePlatform({ failFirst: 1000, status: 422 });
    let ob;
    let notices = 0;
    ob = new Outbox({ sid: nextSid(), uuid: 'u-9', url: platform.base, token: 't', cfg: cfg(), onDrop: () => { notices++; ob.event({ kind: 'error', text: 'dropped', outbox_drop: true }); } });
    ob.send('state', { status: 'x' });
    await ob.drained();
    assert.equal(notices, 1);
    assert.equal(ob.pending(), 0);
    ob.stop();
    await platform.close();
});

test('event text is capped at 2000 characters before it is queued', () => {
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-10', url: 'http://127.0.0.1:9', token: 't', cfg: cfg() });
    const e = ob.event({ kind: 'chat', text: 'x'.repeat(10000), speaker: 'y'.repeat(500) });
    assert.equal(e.text.length, 2000);
    assert.equal(e.speaker.length, 200);
    ob.stop();
});

test('events are batched (up to the batch size) instead of one request per line', async () => {
    const platform = await h.fakePlatform();
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-5', url: platform.base, token: 't', cfg: { ...cfg(), maxBatch: 4 } });
    for (let i = 0; i < 10; i++) ob.event({ kind: 'transcript', text: `l${i}` });
    await ob.drained();
    assert.deepEqual(platform.received.map((r) => r.body.events.length), [4, 4, 2]);
    ob.stop();
    await platform.close();
});

test('meetings without a callback_url (legacy/invite) queue nothing', () => {
    const ob = new Outbox({ sid: nextSid(), uuid: 'u-6', url: null, token: null, cfg: cfg() });
    assert.equal(ob.event({ kind: 'transcript', text: 'x' }), null);
    ob.send('state', { status: 'live' });
    assert.equal(ob.pending(), 0);
});
