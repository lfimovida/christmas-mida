// Real worker process, synthetic providers. Restart preserves provider and worker state.
import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import { fileURLToPath } from 'node:url';
import WebSocket from 'ws';
import * as h from './harness.mjs';
import { syntheticMp3, syntheticGlb, syntheticPng } from './synthetic-assets.mjs';
import { inventoryAssets } from '../lib/assets.js';

const local = fileURLToPath(new URL('../../../.local-validation/', import.meta.url));
const root = path.resolve(process.env.MIDA_LOCAL_DATA_DIR || '');
const relative = path.relative(local, root);
const port = Number(process.env.WORKER_PORT), controlPort = Number(process.env.CTRL_PORT);
if (process.env.LF_MIDA_INTEGRATED_OFFLINE !== '1' || !relative || relative.startsWith('..') || path.isAbsolute(relative)
    || ![port, controlPort].every(n => Number.isInteger(n) && n > 1024 && n < 65536) || port === controlPort) throw Error('Invalid isolated fixture configuration');
fs.mkdirSync(root, { recursive: true });
if (path.relative(fs.realpathSync(local), fs.realpathSync(root)).startsWith('..')) throw Error('Fixture directory escapes worktree');
const cfg = h.lib.config.config;
Object.assign(cfg, { dataDir: root, assetsDir: path.join(root, 'assets'), allowUnsignedRecall: false, invites: false,
    legacyAdmin: false, pollMs: 250, workerToken: h.WORKER_TOKEN, publicUrl: `http://127.0.0.1:${port}`,
    callbackOrigins: ['http://127.0.0.1:8434'], mediaHosts: ['127.0.0.1'] });
cfg.azure.deployment = 'synthetic-e2e-chat';
cfg.speech.voice = 'synthetic-e2e-voice';
Object.assign(cfg.callbacks, { timeoutMs: 15000, retryBaseMs: 1000, retryMaxMs: 2000 });
cfg.recordingRecovery.retryMs = 1000;
fs.mkdirSync(cfg.assetsDir, { recursive: true });
fs.writeFileSync(path.join(cfg.assetsDir, 'mida.glb'), syntheticGlb());
fs.writeFileSync(path.join(cfg.assetsDir, 'mida-fallback.png'), syntheticPng());
fs.writeFileSync(path.join(cfg.assetsDir, 'manifest.json'), JSON.stringify(inventoryAssets(cfg.assetsDir, fileURLToPath(new URL('../node_modules/three', import.meta.url)))));
const providerFile = path.join(root, 'provider-state.json');
const provider = fs.existsSync(providerFile) ? JSON.parse(fs.readFileSync(providerFile, 'utf8')) : { next: 1, bots: {}, creates: [], starts: [], stops: [] };
const recall = h.fakeRecall();
for (const bot of Object.values(provider.bots)) recall.bots.set(bot.id, bot);
const save = () => {
    provider.bots = Object.fromEntries(recall.bots);
    fs.writeFileSync(providerFile + '.tmp', JSON.stringify(provider), { mode: 0o600 });
    fs.renameSync(providerFile + '.tmp', providerFile);
};
const create = recall.createBot.bind(recall);
recall.createBot = async payload => {
    const bot = await create(payload);
    recall.bots.delete(bot.id);
    bot.id = `bot-e2e-${provider.next++}`;
    recall.bots.set(bot.id, bot);
    provider.creates.push({ id: bot.id, ...payload.metadata, recording_config: payload.recording_config });
    save();
    return bot;
};
const startRecording = recall.startRecording.bind(recall), stopRecording = recall.stopRecording.bind(recall);
recall.startRecording = async (...args) => { await startRecording(...args); provider.starts.push({ id: args[0] }); save(); };
recall.stopRecording = async (...args) => { await stopRecording(...args); provider.stops.push({ id: args[0] }); save(); };
const fakeChat = h.fakeChat();
const deps = h.fakeDeps({ recall,
    verifyCaptureAuthority: async ({ operation, uuid, generation, botId }) => ({
        verified: true, operation, uuid, generation, botId, expiresAt: new Date(Date.now() + 30 * 60 * 1000).toISOString(),
        evidenceHash: 'f'.repeat(64), authorityId: 'synthetic-only', policyVersion: 'fixture-v1', noticeVersion: 'fixture-v1',
        participantIds: [worker.byUuid(uuid)?.meta.title?.includes('Alfa') ? 'Ana Alfa' : worker.byUuid(uuid)?.meta.title?.includes('Beta') ? 'Bruno Beta' : 'Synthetic'],
        admissionsControlled: true, postProcessingAllowed: true,
    }),
    chat: (messages, options = {}) => fakeChat(messages, { ...options, onUsage: total => options.onUsage?.(total, {
        input_tokens: 6, output_tokens: 4, provider: 'azure_openai', service: 'chat', model: 'synthetic-e2e-chat', deployment: 'synthetic-e2e-chat', unit: 'token',
    }) }),
    tts: async () => ({ audio: syntheticMp3(), visemes: [[0, 0], [200, 2], [1200, 3], [2400, 0]] }),
    fetchMedia: async url => {
        const u = new URL(url);
        if (u.origin !== `http://127.0.0.1:${controlPort}` || !/^\/media\/bot-e2e-\d+\.(mp3|json)$/.test(u.pathname)) throw Error('Non-fixture media refused');
        const file = path.join(root, path.basename(u.pathname));
        return fs.existsSync(file) ? new Response(fs.readFileSync(file)) : new Response('', { status: 404 });
    },
    fetchCallback: (url, options) => {
        if (new URL(url).origin !== 'http://127.0.0.1:8434') throw Error('Non-Laravel callback refused');
        return fetch(url, options);
    },
});
const worker = h.lib.app.createWorker({ deps });
const streams = new Map();
await new Promise(resolve => worker.server.listen(port, '127.0.0.1', resolve));
const json = (res, value, status = 200) => res.writeHead(status, { 'content-type': 'application/json' }).end(JSON.stringify(value));
const control = http.createServer(async (req, res) => {
    if (req.headers.authorization !== `Bearer ${h.WORKER_TOKEN}`) return json(res, { error: 'unauthorized' }, 401);
    try {
        const pathname = new URL(req.url, 'http://127.0.0.1').pathname;
        if (req.method === 'GET' && pathname === '/snapshot') return json(res, {
            creates: provider.creates, starts: provider.starts, stops: provider.stops, imap: cfg.invites, unsigned: cfg.allowUnsignedRecall,
            meetings: [...worker.meetings.values()].map(m => ({ uuid: m.meta.uuid, generation: m.meta.generation,
                bot_id: m.meta.botId, avatar_url: `${cfg.publicUrl}/avatar?s=${m.sid}&t=${m.meta.avatarToken}${m.meta.gpu ? '' : '&mode=2d'}`,
                status: m.meta.status, capture: m.captureControl?.snapshot(), muted: m.meta.muted, usage: m.state().usage,
                outbox: m.outbox.state.items.length, artifactAck: m.meta.artifactAck || null, avatars: m.avatars.size })),
        });
        let raw = '';
        for await (const chunk of req) { raw += chunk; if (raw.length > 1024 * 1024) throw Error('Fixture body too large'); }
        const body = JSON.parse(raw || '{}');
        const m = worker.byUuid(body.uuid);
        if (!m) return json(res, { error: 'meeting not found' }, 404);
        if (pathname === '/live') {
            recall.setStatus(m.meta.botId, 'joining_call');
            recall.setStatus(m.meta.botId, 'in_call_not_recording');
            save();
            await worker.pollAll();
        } else if (pathname === '/feed') {
            let ws = streams.get(m.sid);
            if (!ws) {
                ws = new WebSocket(`ws://127.0.0.1:${port}/ws/recall?sid=${m.sid}&generation=${m.meta.generation}`, { headers: h.signedRecallHeaders() });
                await new Promise((resolve, reject) => { ws.once('open', resolve); ws.once('error', reject); });
                streams.set(m.sid, ws);
            }
            const offset = m.lastRel;
            const who = { id: body.speaker || 'Synthetic', name: body.speaker || 'Synthetic' };
            const event = (type, data, relative) => JSON.stringify({ event: type, data: { bot: { id: m.meta.botId }, data: { ...data, participant: who, timestamp: { relative: relative + offset } } } });
            const audio = Buffer.alloc(32000);
            Buffer.concat([h.MARKER, Buffer.from(body.text)]).copy(audio);
            ws.send(event('participant_events.join', {}, .1));
            ws.send(event('participant_events.speech_on', {}, .2));
            ws.send(event('audio_mixed_raw.data', { buffer: audio.toString('base64') }, .3));
            ws.send(event('participant_events.speech_off', {}, 1.3));
            await h.waitFor(() => h.lib.store.readJsonl(m.sid, 'live.jsonl').some(line => line.text === body.text));
        } else if (pathname === '/media') {
            const lines = h.lib.store.readJsonl(m.sid, 'live.jsonl').filter(line => !line.mida);
            const transcript = lines.map(line => ({ participant: { name: line.speaker }, words: line.text.split(' ').map(text => ({ text, start_timestamp: { relative: line.rel }, end_timestamp: { relative: line.end } })) }));
            const base = `http://127.0.0.1:${controlPort}/media/${m.meta.botId}`;
            fs.writeFileSync(path.join(root, `${m.meta.botId}.mp3`), syntheticMp3());
            fs.writeFileSync(path.join(root, `${m.meta.botId}.json`), JSON.stringify(transcript));
            recall.setMedia(m.meta.botId, { audioUrl: base + '.mp3', transcriptUrl: base + '.json' });
            save();
        } else if (pathname === '/end') {
            recall.setStatus(m.meta.botId, 'call_ended');
            recall.setStatus(m.meta.botId, 'done');
            save();
            await worker.pollAll();
            streams.get(m.sid)?.close();
            streams.delete(m.sid);
        } else if (pathname === '/poll') await worker.pollAll();
        else return json(res, { error: 'unknown fixture control' }, 404);
        json(res, { ok: true });
    } catch (error) { json(res, { error: error.message }, 500); }
});
await new Promise(resolve => control.listen(controlPort, '127.0.0.1', resolve));
console.log('READY integrated synthetic worker');
