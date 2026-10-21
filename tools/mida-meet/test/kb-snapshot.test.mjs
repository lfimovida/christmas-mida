import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { documentDigest, validateSnapshot, publishSnapshot, recoverSnapshot } from '../lib/snapshot.js';
import { config } from '../lib/config.js';
import { kbSize, reloadKb, readKbFile } from '../lib/kb.js';

function fixture(t) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-authorized-kb-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const chunks = [{ src: 'manual', h: 'Synthetic', c: 'Synthetic general manual only', e: [1, 0] }];
    const doc = { id: 'manual', source: 'fixture://manual', sha256: documentDigest(chunks), chunks };
    const snapshot = { schema: 'mida-kb', version: '1.0', documents: [doc] };
    const authorization = { schema: 'mida-kb-authorization', version: '1.0', documents: [{ ...doc, kind: 'manual', chunks: 1, embedding_dimensions: 2 }] };
    const input = path.join(root, 'input.json');
    fs.writeFileSync(input, JSON.stringify(snapshot));
    fs.writeFileSync(path.join(root, 'AUTH.json'), JSON.stringify(authorization));
    return { root, snapshot, authorization, input };
}

test('atomic publication rejects incomplete or invalid snapshots without replacing the committed version', (t) => {
    const f = fixture(t);
    const first = publishSnapshot(f);
    const pointer = fs.readFileSync(path.join(f.root, 'CURRENT'), 'utf8');
    for (const invalid of [
        { ...f.snapshot, version: '2.0' }, { ...f.snapshot, documents: [] },
        { ...f.snapshot, documents: [f.snapshot.documents[0], f.snapshot.documents[0]] },
        { ...f.snapshot, documents: [{ ...f.snapshot.documents[0], chunks: [] }] },
    ]) {
        fs.writeFileSync(f.input, JSON.stringify(invalid));
        assert.throws(() => publishSnapshot(f));
        assert.equal(fs.readFileSync(path.join(f.root, 'CURRENT'), 'utf8'), pointer);
    }
    assert.deepEqual(recoverSnapshot(f.root), f.snapshot);
    assert.ok(fs.existsSync(first.path));
});

test('integrity, duplicate IDs, dimensions and nonfinite or zero vectors fail closed', (t) => {
    const f = fixture(t);
    for (const vector of [[0, 0], [1], [Infinity, 0], [1e308, 1e308]]) {
        const snapshot = structuredClone(f.snapshot);
        snapshot.documents[0].chunks[0].e = vector;
        assert.throws(() => validateSnapshot(snapshot, { authorization: f.authorization }));
    }
    const modified = structuredClone(f.snapshot);
    modified.documents[0].chunks[0].c = 'Unexpected content';
    assert.throws(() => validateSnapshot(modified, { authorization: f.authorization }), /integrity/);
    const operationalMetadata = structuredClone(f.snapshot);
    operationalMetadata.documents[0].customer = { name: 'Synthetic excluded customer' };
    assert.throws(() => validateSnapshot(operationalMetadata, { authorization: f.authorization }));
    const other = { ...f.authorization.documents[0], id: 'other' };
    assert.throws(() => validateSnapshot({ ...f.snapshot, documents: [f.snapshot.documents[0], f.snapshot.documents[0]] },
        { authorization: { ...f.authorization, documents: [...f.authorization.documents, other] } }));
    const operational = structuredClone(f.authorization);
    operational.documents[0].kind = 'process';
    assert.throws(() => validateSnapshot(f.snapshot, { authorization: operational }));
});

test('recovery uses only the committed previous version and CURRENT paths cannot escape', (t) => {
    const f = fixture(t);
    const first = publishSnapshot(f);
    fs.writeFileSync(f.input, JSON.stringify({ ...f.snapshot, revision: 2 }));
    const second = publishSnapshot(f);
    fs.writeFileSync(second.path, '{corrupt');
    assert.deepEqual(recoverSnapshot(f.root), f.snapshot);
    fs.writeFileSync(path.join(f.root, 'CURRENT'), JSON.stringify({ schema: 'mida-kb-registry', version: '1.0', current: '../input.json', previous: [path.basename(first.path)] }));
    assert.throws(() => recoverSnapshot(f.root), /registry/);
});

test('revocation invalidates cached knowledge even when reload fails and blocks previous-version recovery', (t) => {
    const f = fixture(t);
    const previousDir = config.dataDir;
    config.dataDir = f.root;
    t.after(() => { config.dataDir = previousDir; });
    const first = publishSnapshot(f);
    assert.equal(reloadKb(), 1);
    const one = readKbFile(first.path);
    const two = readKbFile(first.path);
    assert.notEqual(one, two);
    assert.ok(Object.isFrozen(one[0].e));
    assert.throws(() => one[0].e.push(2));
    fs.writeFileSync(f.input, JSON.stringify({ ...f.snapshot, revision: 2 }));
    const next = publishSnapshot(f);
    fs.writeFileSync(next.path, '{corrupt');
    assert.equal(reloadKb(), 1);
    fs.writeFileSync(path.join(f.root, 'AUTH.json'), JSON.stringify({ ...f.authorization, documents: [] }));
    assert.throws(() => reloadKb(), /authorization/);
    assert.equal(kbSize(), 0);
    assert.throws(() => recoverSnapshot(f.root), /authorization/);
    fs.writeFileSync(path.join(f.root, 'kb.json'), JSON.stringify([{ src: 'operational', c: 'legacy', e: [1] }]));
    assert.throws(() => readKbFile(path.join(f.root, 'kb.json')));
});

test('offline preparation uses external approval and publishes only explicitly selected general records', (t) => {
    const f = fixture(t);
    const records = path.join(f.root, 'records.json');
    fs.writeFileSync(records, JSON.stringify([{ ...f.snapshot.documents[0], approved: true }, { id: 'customer', approved: true, secret: 'synthetic excluded' }]));
    const result = spawnSync(process.execPath, [new URL('../scripts/prepare-kb.mjs', import.meta.url).pathname.replace(/^\/(\w:)/, '$1'), records, f.root, 'manual'], { encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(recoverSnapshot(f.root).documents.length, 1);
    const rejected = spawnSync(process.execPath, [new URL('../scripts/prepare-kb.mjs', import.meta.url).pathname.replace(/^\/(\w:)/, '$1'), records, f.root, 'customer'], { encoding: 'utf8' });
    assert.notEqual(rejected.status, 0);
    assert.equal(recoverSnapshot(f.root).documents[0].id, 'manual');
    fs.writeFileSync(records, JSON.stringify([f.snapshot.documents[0], f.snapshot.documents[0]]));
    const duplicate = spawnSync(process.execPath, [new URL('../scripts/prepare-kb.mjs', import.meta.url).pathname.replace(/^\/(\w:)/, '$1'), records, f.root, 'manual'], { encoding: 'utf8' });
    assert.notEqual(duplicate.status, 0);
});
