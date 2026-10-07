import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, resolve, join } from 'node:path';
import { bundleDir } from './bundleDir.mjs';
import { render, find, act } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const dir = bundleDir('whatsapp-transcription-');
const stub = join(dir, 'axios.mjs');
const output = join(dir, 'component.mjs');
writeFileSync(stub, 'export default { post: (...a) => globalThis.__post(...a), get: (...a) => globalThis.__get(...a) };');
await build({ entryPoints: [join(root, 'resources/js/Components/ProcessManagement/WhatsAppMedia.jsx')], bundle: true, format: 'esm', platform: 'node', outfile: output, external: ['react', 'react-dom', 'react/jsx-runtime'], banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" }, alias: { '@': join(root, 'resources/js'), axios: stub } });
const { VoiceTranscription } = await import(pathToFileURL(output).href);
const base = { transcribeUrl: '/transcribe', transcriptionStatusUrl: '/status', transcriptionStatus: 'idle', transcription: null, transcribedAt: null, noSpeech: false };
let posts; let gets;
globalThis.__post = (url, body) => new Promise((resolve, reject) => posts.push({ url, body, resolve, reject }));
globalThis.__get = (url) => new Promise((resolve, reject) => gets.push({ url, resolve, reject }));
const text = (n) => n?.text ?? (n?.children ?? []).map(text).join('');
function mount(props = base) { posts = []; gets = []; let update; const tree = render(React.createElement(function Fixture() { const [p, setP] = React.useState(props); update = setP; return p ? React.createElement(VoiceTranscription, p) : null; })); return { tree, update: (p) => act(() => update(p)) }; }
function click(tree) { let pending; act(() => { pending = find(tree, 'button').props.onClick(); }); return pending; }
const settle = async (promise) => act(async () => { await promise; });

{ const { tree } = mount(); const p = click(tree); click(tree); assert.equal(posts.length, 1); posts[0].resolve({ data: { status: 'pending', attempt: 'a1' } }); await settle(p); assert.equal(gets.length, 1); gets[0].resolve({ data: { status: 'completed', attempt: 'a1', transcription: 'synthetic', transcribed_at: 'now', no_speech: false } }); await settle(Promise.resolve()); assert.match(text(tree), /synthetic/); console.log('  ok - POST once, pending poll, completed'); }
{ const { tree } = mount({ ...base, transcriptionStatus: 'pending', transcriptionAttempt: 'a2' }); assert.equal(posts.length, 0); assert.equal(gets.length, 1); gets[0].resolve({ data: { status: 'failed', attempt: 'a2', message: 'Falha segura' } }); await settle(Promise.resolve()); assert.match(text(tree), /Falha segura/); console.log('  ok - reload pending polls without POST and handles failed'); }
{ const { tree } = mount(); const p = click(tree); posts[0].reject({ response: { data: { message: 'Erro seguro' } } }); await settle(p); assert.match(text(tree), /Erro seguro/); assert.equal(find(tree, 'button').props.disabled, false); const retry = click(tree); assert.deepEqual(posts[1].body, { retry: true }); posts[1].resolve({ data: { status: 'completed', transcription: 'retry result' } }); await settle(retry); console.log('  ok - failed POST enables retry with retry flag'); }
{ const { tree, update } = mount(); const old = click(tree); update({ ...base, transcribeUrl: '/new', transcriptionStatusUrl: '/new-status' }); posts[0].resolve({ data: { status: 'completed', attempt: 'old', transcription: 'old result' } }); await settle(old); assert.doesNotMatch(text(tree), /old result/); console.log('  ok - stale POST cannot overwrite switched message'); }
{ const { tree, update } = mount({ ...base, transcriptionStatus: 'pending', transcriptionAttempt: 'a1' }); const firstGet = gets[0]; update({ ...base, transcriptionStatus: 'pending', transcriptionAttempt: 'a2', transcription: 'new cached' }); firstGet.resolve({ data: { status: 'completed', attempt: 'a1', transcription: 'old result' } }); await settle(Promise.resolve()); assert.match(text(tree), /new cached/); assert.doesNotMatch(text(tree), /old result/); console.log('  ok - stale GET cannot overwrite new attempt'); }
{ const { tree } = mount({ ...base, noSpeech: true }); const first = click(tree); assert.deepEqual(posts[0].body, { retry: true }); posts[0].resolve({ data: { status: 'completed', transcription: '', no_speech: true } }); await settle(first); const retry = click(tree); click(tree); assert.equal(posts.length, 2); assert.deepEqual(posts[1].body, { retry: true }); posts[1].resolve({ data: { status: 'completed', transcription: 'speech after retry', no_speech: false } }); await settle(retry); assert.match(text(tree), /speech after retry/); console.log('  ok - no-speech retry and immediate double-click guard'); }
{
    const { tree, update } = mount();
    const old = click(tree);
    update({ ...base, transcribeUrl: '/new', transcriptionStatusUrl: '/new-status' });
    const current = click(tree);
    posts[0].resolve({ data: { status: 'completed', transcription: 'OLD_PRIVATE_RESULT' } });
    await settle(old);
    click(tree);
    assert.equal(posts.length, 2, 'stale completion must not unlock the current request');
    posts[1].resolve({ data: { status: 'pending', attempt: 'new' } });
    await settle(current);
    assert.equal(gets[0].url, '/new-status');
    gets[0].resolve({ data: { status: 'completed', attempt: 'new', transcription: 'NEW_RESULT' } });
    await settle(Promise.resolve());
    assert.match(text(tree), /NEW_RESULT/);
    assert.doesNotMatch(text(tree), /OLD_PRIVATE_RESULT/);
    console.log('  ok - old POST cannot unlock or overwrite newer POST');
}
{
    const originalSet = globalThis.setTimeout;
    const originalClear = globalThis.clearTimeout;
    const timers = new Map();
    let nextId = 0;
    globalThis.setTimeout = (fn) => { const id = ++nextId; timers.set(id, fn); return id; };
    globalThis.clearTimeout = (id) => timers.delete(id);
    try {
        const { tree, update } = mount({ ...base, transcriptionStatus: 'pending' });
        assert.equal(find(tree, 'button').props.disabled, true);
        gets[0].resolve({ data: { status: 'pending', attempt: 'a' } });
        await settle(Promise.resolve());
        assert.equal(timers.size, 1);
        const [id, tick] = timers.entries().next().value;
        timers.delete(id);
        act(() => { tick(); });
        assert.equal(gets.length, 2);
        assert.equal(posts.length, 0);
        update(null);
        gets[1].resolve({ data: { status: 'pending', attempt: 'a' } });
        await settle(Promise.resolve());
        assert.equal(timers.size, 0, 'unmounted poll cannot schedule another request');
        assert.equal(find(tree, 'button'), null);
        console.log('  ok - repeated GET only, disabled pending, unmount cancels polling');
    } finally {
        globalThis.setTimeout = originalSet;
        globalThis.clearTimeout = originalClear;
    }
}
console.log('8 ok');
