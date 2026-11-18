#!/usr/bin/env node
// LF-100390 — a phone call without a phone number. This script plays ACS (its REST API and the
// media WebSocket) and the caller (an Azure pt-PT voice saying the --say lines), against a REAL
// worker started on this machine. Mida's side of the call is saved as a WAV, and the timings
// come from the worker's metrics.jsonl.
//
//   1. start the worker pointed at this script's fake ACS:
//        ACS_ENDPOINT=http://127.0.0.1:47811 ACS_KEY=ZmFrZQ== CALLS_PUBLIC_URL=http://127.0.0.1:3000 \
//        CALLS_ALLOW_HTTP=1 CALLS_ALLOWED_NUMBERS=+351900000001=482193 CALLS_WEBHOOK_TOKEN=<24+ chars> \
//        AZURE_SPEECH_KEY=… MIDA_PLATFORM_URL=… MIDA_CHANNEL_DOORWAY_KEY=… node server.js
//      (with --stub-platform: MIDA_PLATFORM_URL=http://127.0.0.1:47812 MIDA_CHANNEL_DOORWAY_KEY=stub-key)
//   Say the PIN with pauses («O meu código é quatro, oito, dois, um, nove, três.»): run together, Azure STT returns nothing.
//   2. AZURE_SPEECH_KEY=… CALLS_WEBHOOK_TOKEN=<same> node scripts/fake-call.mjs \
//        --say "O meu código é quatro, oito, dois, um, nove, três." --say "Quantos processos tenho em análise?" [--stub-platform]
import http from 'node:http';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import WebSocket from 'ws';
import sdk from 'microsoft-cognitiveservices-speech-sdk';

const args = process.argv.slice(2);
const says = [];
let stub = false;
for (let i = 0; i < args.length; i++) {
    if (args[i] === '--say') says.push(args[++i]);
    else if (args[i] === '--stub-platform') stub = true;
}
const env = process.env;
const worker = env.WORKER_URL || 'http://127.0.0.1:3000';
const from = env.FAKE_CALLER || '+351900000001';
const acsPort = Number(env.FAKE_ACS_PORT || 47811);
const stubPort = Number(env.FAKE_PLATFORM_PORT || 47812);
const gapMs = Number(env.FAKE_GAP_MS || 9000);
if (!says.length || !env.AZURE_SPEECH_KEY || !env.CALLS_WEBHOOK_TOKEN) {
    console.error('usage: AZURE_SPEECH_KEY=… CALLS_WEBHOOK_TOKEN=… node scripts/fake-call.mjs --say "…" [--say "…"] [--stub-platform]');
    process.exit(2);
}

/** The caller's voice: a different pt-PT voice than Mida's, 16 kHz raw PCM. */
function callerPcm(text) {
    return new Promise((resolve, reject) => {
        const cfg = sdk.SpeechConfig.fromSubscription(env.AZURE_SPEECH_KEY, env.AZURE_SPEECH_REGION || 'westeurope');
        cfg.speechSynthesisOutputFormat = sdk.SpeechSynthesisOutputFormat.Raw16Khz16BitMonoPcm;
        cfg.speechSynthesisVoiceName = env.FAKE_CALLER_VOICE || 'pt-PT-DuarteNeural';
        const s = new sdk.SpeechSynthesizer(cfg, null);
        s.speakTextAsync(text, (r) => { s.close(); r.reason === sdk.ResultReason.SynthesizingAudioCompleted ? resolve(Buffer.from(r.audioData)) : reject(new Error('caller TTS failed')); }, (e) => { s.close(); reject(new Error(String(e))); });
    });
}

function wav(pcm, rate = 16000) {
    const h = Buffer.alloc(44);
    h.write('RIFF', 0); h.writeUInt32LE(36 + pcm.length, 4); h.write('WAVE', 8); h.write('fmt ', 12);
    h.writeUInt32LE(16, 16); h.writeUInt16LE(1, 20); h.writeUInt16LE(1, 22); h.writeUInt32LE(rate, 24);
    h.writeUInt32LE(rate * 2, 28); h.writeUInt16LE(2, 32); h.writeUInt16LE(16, 34); h.write('data', 36); h.writeUInt32LE(pcm.length, 40);
    return Buffer.concat([h, pcm]);
}

const readJson = (req) => new Promise((r) => { let s = ''; req.on('data', (c) => { s += c; }); req.on('end', () => r(s ? JSON.parse(s) : {})); });

let answered;
const answeredP = new Promise((r) => { answered = r; });
let terminated;
const terminatedP = new Promise((r) => { terminated = r; });

// Fake ACS REST: answer → remember the media URL; terminate → the worker hung up.
const acs = http.createServer(async (req, res) => {
    const body = await readJson(req);
    if (req.url.startsWith('/calling/callConnections:answer')) {
        answered(body);
        res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ callConnectionId: 'fake-cc' }));
    } else if (/:terminate/.test(req.url)) {
        terminated();
        res.writeHead(204).end();
    } else {
        res.writeHead(200).end('{}');
    }
}).listen(acsPort, '127.0.0.1');

// Optional stub doorway: signs like the platform, answers «Ouvi: …».
let stubServer = null;
if (stub) {
    const key = 'stub-key';
    stubServer = http.createServer(async (req, res) => {
        const raw = await new Promise((r) => { let s = ''; req.on('data', (c) => { s += c; }); req.on('end', () => r(s)); });
        const b = JSON.parse(raw);
        const out = JSON.stringify({ reply: `Ouvi: ${b.text}. Isto é uma resposta de teste, sem a plataforma.` });
        res.writeHead(200, { 'content-type': 'application/json', 'X-Mida-Channel-Signature': crypto.createHmac('sha256', key).update(`${b.nonce}.${out}`).digest('hex') }).end(out);
    }).listen(stubPort, '127.0.0.1');
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const lines = await Promise.all(says.map(callerPcm));

await fetch(`${worker}/acs/incoming?token=${encodeURIComponent(env.CALLS_WEBHOOK_TOKEN)}`, {
    method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify([{ eventType: 'Microsoft.Communication.IncomingCall', data: { from: { kind: 'phoneNumber', rawId: `4:${from}`, phoneNumber: { value: from } }, to: { phoneNumber: { value: '+351210000000' } }, incomingCallContext: 'fake-context' } }]),
});
const ans = await Promise.race([answeredP, sleep(5000).then(() => null)]);
if (!ans) { console.error('the worker did not answer (allowlist? token? ACS_ENDPOINT?)'); process.exit(1); }

const ws = new WebSocket(ans.mediaStreamingOptions.transportUrl);
const out = [];
ws.on('message', (d) => {
    const m = JSON.parse(String(d));
    if (m.Kind === 'AudioData') out.push(Buffer.from(m.AudioData.Data, 'base64'));
    if (m.Kind === 'StopAudio') console.log('  ← StopAudio (barge-in)');
});
await new Promise((r) => ws.on('open', r));
ws.send(JSON.stringify({ kind: 'AudioMetadata', audioMetadata: { encoding: 'PCM', sampleRate: 16000, channels: 1, length: 640 } }));

// Real-time 20 ms frames: silence between lines, the caller's lines after each gap.
const frame = (pcm) => ws.send(JSON.stringify({ kind: 'AudioData', audioData: { data: pcm.toString('base64'), silent: false, timestamp: new Date().toISOString() } }));

async function stream(pcm) {
    for (let i = 0; i < pcm.length; i += 640) {
        if (ws.readyState !== 1) return;
        const f = pcm.subarray(i, i + 640);
        frame(f.length === 640 ? f : Buffer.concat([f, Buffer.alloc(640 - f.length)]));
        await sleep(20);
    }
}
const t0 = Date.now();
for (const [i, pcm] of lines.entries()) {
    await stream(Buffer.alloc(32 * gapMs));
    console.log(`→ caller: «${says[i]}» at ${((Date.now() - t0) / 1000).toFixed(1)} s`);
    await stream(pcm);
}
await stream(Buffer.alloc(32 * gapMs));
console.log('→ caller: «adeus»');
await stream(await callerPcm('Obrigado, adeus.'));
await Promise.race([terminatedP, sleep(15000)]);
ws.close();
acs.close();
stubServer?.close();

const dir = env.DATA_DIR || './data';
fs.mkdirSync(dir, { recursive: true });
const file = path.join(dir, `fake-call-${new Date().toISOString().replace(/[:.]/g, '-')}.wav`);
fs.writeFileSync(file, wav(Buffer.concat(out)));
console.log(`Mida's audio: ${file} (${(Buffer.concat(out).length / 32000).toFixed(1)} s)`);

