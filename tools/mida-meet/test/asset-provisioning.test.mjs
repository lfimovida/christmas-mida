import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { lib, startWorker } from '../test-support/harness.mjs';
import { syntheticGlb, syntheticPng } from '../test-support/synthetic-assets.mjs';
import { inventoryAssets, validateAssets, assetAvailability } from '../lib/assets.js';

const threeRoot = fileURLToPath(new URL('../node_modules/three', import.meta.url));

function setup(t) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-assets-'));
    const previous = lib.config.config.assetsDir;
    t.after(() => { lib.config.config.assetsDir = previous; fs.rmSync(root, { recursive: true, force: true }); });
    fs.writeFileSync(path.join(root, 'mida-fallback.png'), syntheticPng());
    fs.writeFileSync(path.join(root, 'mida.glb'), syntheticGlb());
    const manifest = inventoryAssets(root, threeRoot);
    fs.writeFileSync(path.join(root, 'manifest.json'), JSON.stringify(manifest));
    lib.config.config.assetsDir = root;
    return { root, manifest };
}

test('HTTP loader validates real synthetic GLB and fallback; corruption after start is blocked', async (t) => {
    const { root } = setup(t);
    const w = await startWorker();
    t.after(() => w.worker.close());
    const base = `http://127.0.0.1:${w.port}`;
    assert.equal((await fetch(base + '/assets/mida.glb')).status, 200);
    assert.equal((await fetch(base + '/assets/mida-fallback.png')).status, 200);
    assert.equal((await fetch(base + '/vendor/three/examples/jsm/utils/SkeletonUtils.js')).status, 200);
    fs.writeFileSync(path.join(root, 'mida.glb'), 'corrupted synthetic model');
    assert.equal((await fetch(base + '/assets/mida.glb')).status, 404);
    assert.equal((await fetch(base + '/assets/mida-fallback.png')).status, 200);
    fs.writeFileSync(path.join(root, 'mida-fallback.png'), 'corrupted portrait');
    assert.equal((await fetch(base + '/assets/mida-fallback.png')).status, 404);
});

test('invalid dependency or manifest disables 3D independently of the approved fallback', async (t) => {
    const { root, manifest } = setup(t);
    manifest.dependencies[0].files[0].sha256 = '0'.repeat(64);
    fs.writeFileSync(path.join(root, 'manifest.json'), JSON.stringify(manifest));
    assert.deepEqual(assetAvailability(root, threeRoot), { fallback: true, three: false });
    const w = await startWorker();
    t.after(() => w.worker.close());
    const base = `http://127.0.0.1:${w.port}`;
    assert.equal((await fetch(base + '/assets/mida.glb')).status, 404);
    assert.equal((await fetch(base + '/assets/mida-fallback.png')).status, 200);
    manifest.version = '2.0';
    fs.writeFileSync(path.join(root, 'manifest.json'), JSON.stringify(manifest));
    assert.equal((await fetch(base + '/assets/mida-fallback.png')).status, 404);
    assert.equal((await fetch(base + '/assets/manifest.json')).status, 404);
});

test('format checks reject malformed bytes, missing assets and unsafe paths', (t) => {
    const { root, manifest } = setup(t);
    for (const unsafe of ['../mida.glb', 'C:/mida.glb', '\\server\\file', '/mida.glb']) {
        const bad = structuredClone(manifest);
        bad.assets[0].path = unsafe;
        assert.throws(() => validateAssets(bad, root));
    }
    fs.writeFileSync(path.join(root, 'mida-fallback.png'), Buffer.from('not a PNG'));
    assert.throws(() => inventoryAssets(root, threeRoot));
    fs.rmSync(path.join(root, 'mida.glb'));
    assert.throws(() => inventoryAssets(root, threeRoot));
});
