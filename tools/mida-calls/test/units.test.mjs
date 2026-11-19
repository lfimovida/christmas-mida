import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { signRequest, parseEventGrid, parseCallbacks, createAcsClient } from '../lib/acs.js';
import { parseMediaMessage, audioFrame, stopAudioFrame, chunkPcm, Player } from '../lib/media.js';
import { loadConfig, normalizePhone } from '../lib/config.js';
import { CallGuard, maskNumber } from '../lib/guard.js';
import { toSpeech, spokenDigits, pinMatches } from '../lib/spoken.js';
import { createPlatformClient, SIGNATURE_HEADER } from '../lib/platform.js';
import { sentences } from '../lib/engines/cascade.js';
import { baseEnv } from './helpers.mjs';


test('ACS HMAC signature matches an openssl-computed vector', () => {
    const h = signRequest({
        method: 'POST',
        url: 'https://example.communication.azure.com/calling/callConnections:answer?api-version=2025-05-15',
        body: '{"a":1}',
        key: 'c2VjcmV0LWtleS1mb3ItdGVzdA==',
        date: 'Wed, 18 Nov 2026 23:00:00 GMT',
    });
    assert.equal(h['x-ms-content-sha256'], 'AVq9f1zFei3ZS3WQ8ErYCEJzkF7jPsXOvq5iJ2qX+GI=');
    assert.equal(h.Authorization, 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=6yYGDuPTolZKFA4JTELXiOILM/d7F0bqQ5KLrI8hjAM=');
});

test('ACS client: answer asks for bidirectional 16 kHz mixed audio; errors never carry the body', async () => {
    const seen = [];
    const fetchImpl = async (url, init) => {
        seen.push({ url, init });
        if (url.includes(':reject')) return new Response('{"error":{"message":"context abc"}}', { status: 400 });
        return new Response('{"callConnectionId":"cc-1"}', { status: 200 });
    };
    const acs = createAcsClient({ endpoint: 'https://acs.example.test', key: 'a2V5', apiVersion: '2025-05-15', fetchImpl });
    const out = await acs.answer({ incomingCallContext: 'ctx', callbackUri: 'https://cb', transportUrl: 'wss://m', sampleRate: 16000 });
    assert.equal(out.callConnectionId, 'cc-1');
    assert.match(seen[0].url, /\/calling\/callConnections:answer\?api-version=2025-05-15$/);
    const body = JSON.parse(seen[0].init.body);
    assert.deepEqual(body.mediaStreamingOptions, { transportUrl: 'wss://m', transportType: 'websocket', contentType: 'audio', audioChannelType: 'mixed', startMediaStreaming: true, enableBidirectional: true, audioFormat: 'pcm16KMono' });
    assert.match(seen[0].init.headers.Authorization, /^HMAC-SHA256 /);
    await assert.rejects(acs.reject({ incomingCallContext: 'ctx' }), (e) => /HTTP 400/.test(e.message) && !/context abc/.test(e.message));
    await acs.hangUp('cc/1');
    assert.match(seen[2].url, /callConnections\/cc%2F1:terminate/);
});

test('Event Grid: handshake, IncomingCall (both schemas) and callbacks parse', () => {
    assert.deepEqual(parseEventGrid([{ eventType: 'Microsoft.EventGrid.SubscriptionValidationEvent', data: { validationCode: 'v-1' } }]), { validationCode: 'v-1' });
    const inc = parseEventGrid([{ type: 'Microsoft.Communication.IncomingCall', data: { from: { kind: 'phoneNumber', rawId: '4:+351912345678', phoneNumber: { value: '+351912345678' } }, to: { phoneNumber: { value: '+351210000000' } }, incomingCallContext: 'c', correlationId: 'x' } }]);
    assert.equal(inc.incoming[0].from, '+351912345678');
    assert.equal(inc.incoming[0].fromKind, 'phoneNumber');
    assert.deepEqual(parseEventGrid([{ eventType: 'Other', data: {} }]), { incoming: [] });
    assert.deepEqual(parseCallbacks([{ type: 'Microsoft.Communication.CallConnected', data: { callConnectionId: 'cc' } }]), [{ type: 'CallConnected', callConnectionId: 'cc' }]);
});

test('media frames: parse both cases, silent frames keep the clock, outbound shape', () => {
    const pcm = Buffer.from([1, 2, 3, 4]);
    assert.deepEqual(parseMediaMessage(JSON.stringify({ kind: 'AudioMetadata', audioMetadata: { sampleRate: 16000, encoding: 'PCM' } })), { kind: 'metadata', sampleRate: 16000, encoding: 'PCM' });
    const a = parseMediaMessage(JSON.stringify({ kind: 'AudioData', audioData: { data: pcm.toString('base64'), silent: false } }));
    assert.equal(a.kind, 'audio');
    assert.deepEqual([...a.pcm], [1, 2, 3, 4]);
    assert.equal(parseMediaMessage(JSON.stringify({ Kind: 'AudioData', AudioData: { Data: pcm.toString('base64') } })).pcm.length, 4);
    assert.equal(parseMediaMessage(JSON.stringify({ kind: 'AudioData', audioData: { silent: true } }), { frameBytes: 640 }).pcm.length, 640);
    assert.equal(parseMediaMessage('nope').kind, 'invalid');
    assert.deepEqual(JSON.parse(audioFrame(pcm)), { Kind: 'AudioData', AudioData: { Data: 'AQIDBA==' }, StopAudio: null });
    assert.deepEqual(JSON.parse(stopAudioFrame()), { Kind: 'StopAudio', AudioData: null, StopAudio: {} });
    assert.deepEqual(chunkPcm(Buffer.alloc(7000), 16000, 100).map((c) => c.length), [3200, 3200, 600]);
});

test('Player paces at real time and stop() sends StopAudio and drops the queue', async () => {
    let t = 0;
    const timers = [];
    const sent = [];
    const p = new Player({ send: (f) => sent.push(JSON.parse(f)), sampleRate: 16000, now: () => t, setTimer: (fn) => { timers.push(fn); return timers.length; }, clearTimer: () => {} });
    let first = 0;
    const done = p.play(Buffer.alloc(32000), { onFirstAudio: () => first++ }); // 1 s
    assert.equal(first, 1);
    assert.equal(sent.length, 4, '300 ms lead + one chunk sent at once');
    assert.ok(p.speaking);
    assert.equal(p.stop(), true);
    assert.equal(sent.at(-1).Kind, 'StopAudio');
    await done;
    assert.equal(p.queue.length, 0);
    t = 5000;
    assert.equal(p.speaking, false);
});

test('config fails closed', () => {
    assert.doesNotThrow(() => loadConfig(baseEnv()));
    const cfg = loadConfig(baseEnv());
    assert.deepEqual(cfg.allowlist, ['+351912345678', '+351966000111']);
    assert.equal(cfg.pins.get('+351966000111'), '771204', 'each number has its own PIN');
    assert.equal(cfg.sampleRate, 16000);
    for (const [k, v, re] of [
        ['CALLS_ALLOWED_NUMBERS', '', /CALLS_ALLOWED_NUMBERS is required/],
        ['CALLS_ALLOWED_NUMBERS', 'abc', /not a phone number/],
        ['CALLS_ALLOWED_NUMBERS', '+351912345678', /its own PIN of 6-8 digits/],
        ['CALLS_ALLOWED_NUMBERS', '+351912345678=4821', /its own PIN of 6-8 digits/],
        ['CALLS_ALLOWED_NUMBERS', '+351912345678=482193,+351966000111=482193', /share a PIN/],
        ['CALLS_ALLOWED_NUMBERS', '+351912345678=482193,912345678=771204', /listed twice/],
        ['CALLS_PIN', '482193', /CALLS_PIN is gone/],
        ['CALLS_PUBLIC_URL', 'http://x', /https/],
        ['CALLS_WEBHOOK_TOKEN', 'short', /at least 24/],
        ['CALLS_ENGINE', 'gpt', /CALLS_ENGINE/],
        ['MIDA_CHANNEL_DOORWAY_KEY', '', /MIDA_CHANNEL_DOORWAY_KEY is required/],
    ]) {
        assert.throws(() => loadConfig({ ...baseEnv(), [k]: v }), re, `${k}=${v}`);
    }
    assert.throws(() => loadConfig({ ...baseEnv(), CALLS_ENGINE: 'voicelive' }), /VOICELIVE_ENDPOINT is required/);
    assert.equal(loadConfig({ ...baseEnv(), CALLS_ENGINE: 'voicelive', VOICELIVE_ENDPOINT: 'https://v', VOICELIVE_KEY: 'k' }).sampleRate, 24000);
    assert.equal(normalizePhone('4:+351 912-345-678'), '+351912345678');
    assert.equal(normalizePhone('912345678'), '+351912345678');
    assert.equal(normalizePhone('8:acs:abc'), null);
});

test('guard: allowlist, kind, daily cap on disk, Lisbon day rollover', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-calls-guard-'));
    let now = new Date('2026-11-18T22:00:00Z');
    const g = new CallGuard({ allowlist: ['+351912345678'], dailyMinutes: 2, maxCallSeconds: 300, dataDir: dir, now: () => now });
    assert.deepEqual(g.admit('+351912345678'), { ok: true, number: '+351912345678', kind: 'staff' });
    assert.deepEqual(g.admit('+351911111111', 'phoneNumber', { clients: true }), { ok: true, number: '+351911111111', kind: 'client' });
    assert.equal(g.admit('+351911111111').reason, 'not_allowlisted');
    assert.equal(g.admit('8:acs:x', 'communicationUser').reason, 'not_a_phone');
    assert.equal(g.admit(null).reason, 'no_caller_id');
    assert.equal(g.budgetForCall(), 120);
    g.record(100);
    assert.equal(g.admit('+351912345678').reason, 'daily_cap', '20 s left < 30 s');
    const g2 = new CallGuard({ allowlist: ['+351912345678'], dailyMinutes: 2, maxCallSeconds: 300, dataDir: dir, now: () => now });
    assert.equal(g2.remainingSeconds(), 20, 'the cap survives a restart');
    now = new Date('2026-11-19T00:30:00Z'); // 00:30 Lisbon = new day
    assert.equal(g2.admit('+351912345678').ok, true);
    assert.equal(maskNumber('+351912345678'), '…678');
});

test('spoken text: markdown stripped, long replies cut at a sentence; PIN digits', () => {
    assert.equal(toSpeech('**Tem 3 processos:**\n- 5103 [ver](https://x/p/5103)\n- 5104'), 'Tem 3 processos:. 5103 ver. 5104');
    const long = `${'Frase curta com algum conteúdo. '.repeat(40)}`;
    const s = toSpeech(long, 200);
    assert.ok(s.length < 260 && s.endsWith('Tem mais detalhe na plataforma.'));
    assert.equal(spokenDigits('quatro, oito dois um'), '4821');
    assert.equal(spokenDigits('4-8-2-1'), '4821');
    assert.equal(pinMatches('O código é 4821.', '4821'), true);
});

test('PIN match ignores words around the digits but not extra digits', () => {
    assert.equal(pinMatches('é o quatro oito dois um', '4821'), true);
    assert.equal(pinMatches('48210', '4821'), false);
    assert.equal(pinMatches('4822', '4821'), false);
});

test('sentences: short pieces ride with the next', () => {
    assert.deepEqual(sentences('Sim. Tem dois processos em análise. O 5103 está parado.'), ['Sim. Tem dois processos em análise.', 'O 5103 está parado.']);
});

test('LF-101089 config: CALLS_MAX_CONCURRENT 1-10, default 3; clients need the cascade engine', () => {
    assert.equal(loadConfig(baseEnv()).maxConcurrent, 3);
    assert.equal(loadConfig(baseEnv()).clientsEnabled, false);
    assert.throws(() => loadConfig({ ...baseEnv(), CALLS_MAX_CONCURRENT: '0' }), /CALLS_MAX_CONCURRENT/);
    assert.throws(() => loadConfig({ ...baseEnv(), CALLS_MAX_CONCURRENT: '11' }), /CALLS_MAX_CONCURRENT/);
    assert.throws(() => loadConfig({ ...baseEnv(), CALLS_CLIENTS_ENABLED: '1', CALLS_ENGINE: 'voicelive', VOICELIVE_ENDPOINT: 'https://v', VOICELIVE_KEY: 'k' }), /needs CALLS_ENGINE=cascade/);
});

test('LF-101089 platform client path: lookup/verify/turn/end are signed, carry the call ref, never trust an unsigned answer', async () => {
    const key = 'doorway-key';
    const sent = [];
    const fetchImpl = async (url, init) => {
        sent.push({ url, body: JSON.parse(init.body), sig: init.headers[SIGNATURE_HEADER], raw: init.body });
        const path = new URL(url).pathname;
        const payload = { '/mida/phone/lookup': { match: 'none', call_ref: 'R'.repeat(40), can_verify: true },
            '/mida/phone/verify': { verified: false, tries_left: 1, locked: false },
            '/mida/phone/turn': { reply: 'Em termos gerais…' }, '/mida/phone/end': { ok: true } }[path];
        const raw = JSON.stringify(payload);
        const nonce = JSON.parse(init.body).nonce;
        return new Response(raw, { status: 200, headers: { [SIGNATURE_HEADER]: crypto.createHmac('sha256', key).update(`${nonce}.${raw}`).digest('hex') } });
    };
    const p = createPlatformClient({ url: 'https://lf', doorwayKey: key, fetchImpl });
    assert.equal((await p.lookup({ account: '+351939999999' })).call_ref, 'R'.repeat(40));
    assert.equal((await p.verify({ account: '+351939999999', callRef: 'R'.repeat(40), digits: '1234' })).tries_left, 1);
    assert.deepEqual(await p.clientTurn({ account: '+351939999999', callRef: 'R'.repeat(40), text: 'olá' }), { reply: 'Em termos gerais…' });
    await p.end({ account: '+351939999999', callRef: 'R'.repeat(40) });
    assert.deepEqual(sent.map((x) => new URL(x.url).pathname), ['/mida/phone/lookup', '/mida/phone/verify', '/mida/phone/turn', '/mida/phone/end']);
    for (const x of sent) {
        assert.equal(x.body.channel, 'phone');
        assert.equal(x.sig, crypto.createHmac('sha256', key).update(x.raw).digest('hex'));
    }
    assert.equal(sent[1].body.call_ref, 'R'.repeat(40));
    assert.equal(sent[1].body.digits, '1234');
    const unsigned = createPlatformClient({ url: 'https://lf', doorwayKey: key, fetchImpl: async () => new Response('{"verified":true}', { status: 200 }) });
    await assert.rejects(unsigned.verify({ account: '+1', callRef: 'x', digits: '1' }), /not signed/);
});

test('platform doorway: signed body, phone channel, refuses an unsigned answer', async () => {
    const key = 'doorway-key';
    let sentBody;
    let sentSig;
    const reply = (status, payload, { sign = true } = {}) => async (_url, init) => {
        sentBody = init.body;
        sentSig = init.headers[SIGNATURE_HEADER];
        const nonce = JSON.parse(init.body).nonce;
        const raw = JSON.stringify(payload);
        const headers = { 'content-type': 'application/json' };
        if (sign) headers[SIGNATURE_HEADER] = crypto.createHmac('sha256', key).update(`${nonce}.${raw}`).digest('hex');
        return new Response(raw, { status, headers });
    };
    const ok = createPlatformClient({ url: 'https://lf', doorwayKey: key, fetchImpl: reply(200, { reply: 'Tem 2 processos.' }) });
    assert.deepEqual(await ok.turn({ account: '+351912345678', text: 'quantos processos', callId: 'c1' }), { reply: 'Tem 2 processos.' });
    const b = JSON.parse(sentBody);
    assert.equal(b.channel, 'phone');
    assert.equal(b.account, '+351912345678');
    assert.equal(b.direct, true);
    assert.match(b.nonce, /^[A-Za-z0-9_-]{16,128}$/, 'nonce format the controller accepts');
    assert.equal(sentSig, crypto.createHmac('sha256', key).update(sentBody).digest('hex'));
    const unsigned = createPlatformClient({ url: 'https://lf', doorwayKey: key, fetchImpl: reply(200, { reply: 'x' }, { sign: false }) });
    await assert.rejects(unsigned.turn({ account: '+1', text: 't', callId: 'c' }), /not signed/);
    const err = createPlatformClient({ url: 'https://lf', doorwayKey: key, fetchImpl: reply(503, { error: 'assistant_failed' }) });
    await assert.rejects(err.turn({ account: '+1', text: 't', callId: 'c' }), /assistant_failed/);
});

test('guard: wrong PINs are counted per number across calls and lock it until the next Lisbon day', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-calls-pin-'));
    let now = new Date('2026-11-18T10:00:00Z');
    const mk = () => new CallGuard({ allowlist: ['+351912345678', '+351966000111'], dailyMinutes: 30, maxCallSeconds: 300, dataDir: dir, now: () => now });
    const g = mk();
    assert.equal(g.pinFailed('+351912345678'), false);
    assert.equal(g.pinFailed('+351912345678'), false);
    assert.equal(mk().pinFailed('+351912345678'), true, 'third failure, counted from disk by a restarted worker');
    assert.equal(mk().admit('+351912345678').reason, 'pin_locked');
    assert.equal(mk().admit('+351966000111').ok, true, 'the other number is not locked');
    now = new Date('2026-11-19T00:10:00Z');
    assert.equal(mk().admit('+351912345678').ok, true, 'new day, unlocked');
});
