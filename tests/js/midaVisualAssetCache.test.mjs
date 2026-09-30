import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { act, render } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const settle = () => new Promise(resolve => setTimeout(resolve, 10));
async function loadCache() {
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    const outfile = join(mkdtempSync(join(cache, 'asset-cache-')), 'bundle.mjs');
    await build({ entryPoints: [join(root, 'resources/js/Components/Mida/Avatar/visualAssetCache.js')], outfile, bundle: true, format: 'esm', platform: 'node', external: ['react'], logLevel: 'silent',
        plugins: [{ name: 'drei', setup(b) {
            b.onResolve({ filter: /^@react-three\/drei$/ }, () => ({ path: 'drei', namespace: 'stub' }));
            b.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({ contents: 'export const useGLTF={clear(url){globalThis.__midaClears.push(url)}};', loader: 'js' }));
        } }],
    });
    globalThis.__midaClears = [];
    return import(pathToFileURL(outfile).href);
}
function disposableScene() {
    const counts = { geometry: 0, material: 0, texture: 0 };
    const texture = { isTexture: true, dispose() { counts.texture++; } };
    const geometry = { dispose() { counts.geometry++; } };
    const material = { map: texture, normalMap: texture, dispose() { counts.material++; } };
    return { counts, scene: { traverse(callback) { for (let i = 0; i < 2; i++) callback({ isMesh: true, geometry, material }); } } };
}

test('shared URL and resources survive until the last mounted owner leaves', async () => {
    const { useVisualAssetLease, useVisualAssetLeases } = await loadCache();
    const { scene, counts } = disposableScene();
    let drop;
    function Owner() { useVisualAssetLeases(['shared.glb']); useVisualAssetLease('shared.glb', scene); return null; }
    function Wrapper() { const [owners, setOwners] = React.useState(2); drop = setOwners; return React.createElement(React.Fragment, null, owners > 0 && React.createElement(Owner), owners > 1 && React.createElement(Owner)); }
    render(React.createElement(Wrapper));
    act(() => drop(1)); await settle();
    assert.deepEqual(globalThis.__midaClears, []);
    assert.deepEqual(counts, { geometry: 0, material: 0, texture: 0 });
    act(() => drop(0)); await settle();
    assert.deepEqual(globalThis.__midaClears, ['shared.glb']);
    assert.deepEqual(counts, { geometry: 1, material: 1, texture: 1 });
});

test('a child in the asynchronous Canvas renderer protects the previous URL', async () => {
    const { useVisualAssetLease, useVisualAssetLeases } = await loadCache();
    let parent, child, close;
    function Wrapper() {
        const [parentUrl, setParent] = React.useState('old.glb'); parent = setParent;
        const [childUrl, setChild] = React.useState('old.glb'); child = setChild;
        const [visible, setVisible] = React.useState(true); close = () => setVisible(false);
        return visible && React.createElement(Owners, { parentUrl, childUrl });
    }
    function Owners({ parentUrl, childUrl }) { useVisualAssetLeases([parentUrl]); useVisualAssetLease(childUrl); return null; }
    render(React.createElement(Wrapper));
    act(() => parent('new.glb')); await settle();
    assert.deepEqual(globalThis.__midaClears, []);
    act(() => child('new.glb')); await settle();
    assert.deepEqual(globalThis.__midaClears, ['old.glb']);
    act(close); await settle();
    assert.deepEqual(globalThis.__midaClears, ['old.glb', 'new.glb']);
});

test('twenty pending or failed release URLs do not accumulate after switching', async () => {
    const { useVisualAssetLeases } = await loadCache();
    let change, close;
    function Owner({ url }) { useVisualAssetLeases([url]); return null; }
    function Wrapper() { const [url, setUrl] = React.useState('release-0'); change = setUrl; const [visible, setVisible] = React.useState(true); close = () => setVisible(false); return visible && React.createElement(Owner, { url }); }
    render(React.createElement(Wrapper));
    for (let i = 1; i < 20; i++) {
        act(() => change(`release-${i}`)); await settle();
        assert.equal(globalThis.__midaClears.length, i);
        assert.ok(!globalThis.__midaClears.includes(`release-${i}`), 'current asset cannot be cleared');
    }
    act(close); await settle();
    assert.equal(new Set(globalThis.__midaClears).size, 20);
    assert.ok(globalThis.__midaClears.every(url => typeof url === 'string'));
});

test('immediate remount cancels eviction and preserves legacy assets', async () => {
    const { useVisualAssetLease } = await loadCache();
    const { scene, counts } = disposableScene();
    let show;
    function Owner() { useVisualAssetLease('release.glb', scene); useVisualAssetLease(null, scene); return null; }
    function Wrapper() { const [visible, setVisible] = React.useState(true); show = setVisible; return visible && React.createElement(Owner); }
    render(React.createElement(Wrapper));
    act(() => show(false)); act(() => show(true)); await settle();
    assert.deepEqual(globalThis.__midaClears, []);
    assert.equal(counts.geometry, 0);
    act(() => show(false)); await settle();
    assert.deepEqual(globalThis.__midaClears, ['release.glb']);
    assert.equal(counts.geometry, 1);
});
