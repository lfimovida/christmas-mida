import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import * as h from '../test-support/harness.mjs';

const { store } = h.lib;

test('corrupt release receipt is preserved and blocks reuse', () => {
    const uuid = h.uuidFor(980);
    const p = path.join(h.dataDirPath, 'releases');
    fs.mkdirSync(p, { recursive: true });
    const receipt = path.join(p, `${uuid}.json`);
    fs.writeFileSync(receipt, '{broken');
    assert.deepEqual(store.readRelease(uuid), { corrupt: true });
    assert.equal(fs.readFileSync(receipt, 'utf8'), '{broken');
});

test('corrupt JSON is preserved and does not affect another meeting', () => {
    const bad = 'badjson01';
    store.dir(bad);
    const p = store.file(bad, 'report.json');
    fs.writeFileSync(p, '{broken');
    assert.equal(store.readJson(bad, 'report.json'), null);
    assert.equal(fs.readFileSync(p, 'utf8'), '{broken');
    const good = 'goodjson01';
    store.writeJson(good, 'report.json', { generatedAt: 'synthetic' });
    assert.equal(store.readJson(good, 'report.json').generatedAt, 'synthetic');
});

test('corrupt archived metadata fails closed without hiding valid generations', () => {
    const sid = 'archivestore01';
    const sessions = path.join(store.dir(sid), 'sessions');
    fs.mkdirSync(path.join(sessions, '1'), { recursive: true });
    fs.mkdirSync(path.join(sessions, '2'), { recursive: true });
    fs.writeFileSync(path.join(sessions, '1', 'meta.json'), '{broken');
    store.writeFileAtomic(path.join(sessions, '2', 'meta.json'), JSON.stringify({ generation: h.uuidFor(981) }));
    assert.equal(store.archivedGeneration(sid, 'unknown'), true);
    assert.equal(store.archivedGeneration(sid, h.uuidFor(981)), true);
    assert.equal(fs.readFileSync(path.join(sessions, '1', 'meta.json'), 'utf8'), '{broken');
});

test('corrupt receipt refuses API recreation while another meeting still starts', async () => {
    const platform = await h.fakePlatform();
    const worker = await h.startWorker(h.fakeDeps());
    try {
        assert.equal((await worker.api('POST', '/api/meetings', h.createBody(h.uuidFor(980), platform))).status, 409);
        assert.equal((await worker.api('POST', '/api/meetings', h.createBody(h.uuidFor(982), platform))).status, 201);
    } finally { await worker.worker.close(); await platform.close(); }
});

test('corrupt minutes manifest fails safely while another meeting remains usable', async () => {
    const platform = await h.fakePlatform();
    const worker = await h.startWorker(h.fakeDeps());
    try {
        const uuid = h.uuidFor(985);
        await worker.api('POST', '/api/meetings', h.createBody(uuid, platform));
        const meeting = worker.worker.byUuid(uuid);
        fs.writeFileSync(store.file(meeting.sid, 'report.json'), '{"sensitive":"synthetic evidence"}');
        assert.equal(meeting.artifactInfo('minutes').status, 'failed');
        assert.doesNotThrow(() => meeting.sendMinutes());
        assert.match(fs.readFileSync(store.file(meeting.sid, 'report.json'), 'utf8'), /synthetic evidence/);
        assert.equal((await worker.api('POST', '/api/meetings', h.createBody(h.uuidFor(986), platform))).status, 201);
    } finally { await worker.worker.close(); await platform.close(); }
});

test('a corrupt report cannot be overwritten, and a failed atomic rename keeps old bytes and the temporary evidence', () => {
    const sid = 'corruptwrite01';
    const report = store.file(sid, 'report.json');
    fs.writeFileSync(report, '{broken');
    assert.throws(() => store.writeJson(sid, 'report.json', { synthetic: true }), /evidence preserved/);
    assert.equal(fs.readFileSync(report, 'utf8'), '{broken');
    const target = store.file(sid, 'valid.json');
    store.writeFileAtomic(target, '{"old":true}');
    const rename = fs.renameSync;
    try {
        fs.renameSync = () => { throw new Error('synthetic disk failure'); };
        assert.throws(() => store.writeFileAtomic(target, '{"new":true}'), /synthetic disk failure/);
    } finally { fs.renameSync = rename; }
    assert.equal(fs.readFileSync(target, 'utf8'), '{"old":true}');
    assert.ok(fs.readdirSync(store.dir(sid)).some((name) => name.startsWith('valid.json.') && name.endsWith('.tmp')));
});

test('release removes all generations, temporary files and outbox, retaining only a content-free UUID tombstone', () => {
    const uuid = h.uuidFor(983), sid = h.lib.app.sidForUuid(uuid), generation = h.uuidFor(984);
    const folder = store.dir(sid);
    fs.mkdirSync(path.join(folder, 'sessions', '1'), { recursive: true });
    for (const name of ['recording.mp4', 'recording.mp4.part', 'live.jsonl', 'outbox.json', 'report.json', 'sessions/1/recording.mp4', 'sessions/1/report.json']) {
        fs.writeFileSync(path.join(folder, name), 'synthetic content');
    }
    store.releaseReceipt(uuid, generation, { generation, artifacts: { recording: { size: 17, sha256: 'synthetic' } } });
    store.remove(sid);
    assert.equal(fs.existsSync(folder), false);
    const receipt = store.readRelease(uuid);
    assert.equal(receipt.generation, generation);
    assert.doesNotMatch(JSON.stringify(receipt), /synthetic content|callbackToken|participants|meetingUrl/);
});
