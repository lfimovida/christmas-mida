#!/usr/bin/env node
// Optional offline browser qualification; uses a fresh profile and synthetic assets/audio only.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { lib, startWorker, fakeDeps, fakePlatform, createBody, uuidFor, waitFor } from '../test-support/harness.mjs';
import { syntheticGlb, syntheticPng, syntheticMp3 } from '../test-support/synthetic-assets.mjs';
import { inventoryAssets } from '../lib/assets.js';

const executablePath = process.env.MIDA_TEST_BROWSER_EXECUTABLE || chromium.executablePath();
if (!fs.existsSync(executablePath)) throw Error('Local browser unavailable; set MIDA_TEST_BROWSER_EXECUTABLE. No browser is downloaded.');
const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-browser-synthetic-'));
fs.writeFileSync(path.join(root, 'mida.glb'), syntheticGlb());
fs.writeFileSync(path.join(root, 'mida-fallback.png'), syntheticPng());
const threeRoot = fileURLToPath(new URL('../node_modules/three', import.meta.url));
fs.writeFileSync(path.join(root, 'manifest.json'), JSON.stringify(inventoryAssets(root, threeRoot)));
lib.config.config.assetsDir = root;
let invalidAudio = false;
const deps = fakeDeps({ tts: async () => ({ audio: invalidAudio ? Buffer.from('invalid synthetic audio') : syntheticMp3(), visemes: [[0, 0], [200, 2], [1200, 3], [2400, 0]] }) });
const platform = await fakePlatform();
const worker = await startWorker(deps);
let browser;
try {
    browser = await chromium.launch({
        executablePath, headless: true,
        args: ['--autoplay-policy=no-user-gesture-required', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--disable-background-networking', '--disable-component-update'],
    });
    for (const [index, mode] of ['2d', '3d'].entries()) {
        const uuid = uuidFor(980 + index);
        const created = await worker.api('POST', '/api/meetings', createBody(uuid, platform));
        assert.equal(created.status, 201);
        const meeting = worker.worker.byUuid(uuid);
        const outcomes = [];
        const context = await browser.newContext();
        await context.route('**/*', (route) => {
            const url = new URL(route.request().url());
            return url.protocol === 'blob:' || url.hostname === '127.0.0.1' ? route.continue() : route.abort();
        });
        const page = await context.newPage();
        const avatarUrl = new URL(created.json.avatar_url);
        await page.goto(worker.base + avatarUrl.pathname + avatarUrl.search + (mode === '2d' ? '&mode=2d' : ''));
        await page.waitForFunction((expected) => window.__mida?.mode === expected, mode, { timeout: 15000 });
        await waitFor(() => meeting.avatars.size === 1);
        [...meeting.avatars][0].on('message', (raw) => { const message = JSON.parse(raw); if (message.type === 'ended') outcomes.push(message.outcome); });
        const playback = meeting.enqueueSpeak('Synthetic browser qualification');
        if (mode === '3d') {
            assert.equal(await page.evaluate(() => window.__mida.visemes), 2);
            await page.waitForFunction(() => window.__mida.mouth() > 0.1, null, { timeout: 4000 });
        }
        await playback;
        assert.equal(outcomes.at(-1), 'completed', 'valid MP3 must decode and finish');
        invalidAudio = true;
        await meeting.enqueueSpeak('Synthetic invalid audio');
        assert.equal(outcomes.at(-1), 'failed');
        invalidAudio = false;
        const interrupted = meeting.enqueueSpeak('Synthetic interruption');
        await page.waitForFunction(() => document.body.classList.contains('speaking'));
        meeting.broadcast({ type: 'stop' });
        await interrupted;
        assert.equal(outcomes.at(-1), 'interrupted');
        await meeting.enqueueSpeak('Synthetic recovered queue');
        assert.equal(outcomes.at(-1), 'completed');
        console.log(`PASS ${mode}: MP3 completion, invalid audio, interruption, recovered queue${mode === '3d' ? ', timed morph visemes' : ''}`);
        await context.close();
    }
    fs.writeFileSync(path.join(root, 'mida.glb'), 'invalid synthetic model');
    const uuid = uuidFor(982);
    const created = await worker.api('POST', '/api/meetings', createBody(uuid, platform));
    const page = await browser.newPage();
    await page.route('**/*', (route) => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
    const url = new URL(created.json.avatar_url);
    await page.goto(worker.base + url.pathname + url.search);
    await page.waitForFunction(() => window.__mida?.mode === '2d');
    assert.equal(await page.locator('#portrait').evaluate((node) => getComputedStyle(node).display), 'flex');
    console.log('PASS corrupt 3D: existing 2D fallback loaded');
} finally {
    await browser?.close();
    await worker.worker.close();
    await platform.close();
    fs.rmSync(root, { recursive: true, force: true });
}
