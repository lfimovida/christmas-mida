// End-to-end over real HTTP + WebSocket, with ACS, Azure Speech and the platform faked:
// this is the «test path without a number» (scripts/fake-call.mjs does the same with real Azure).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import WebSocket from 'ws';
import { loadConfig } from '../lib/config.js';
import { CallGuard } from '../lib/guard.js';
import { createApp } from '../lib/app.js';
import { LINES } from '../lib/engines/cascade.js';
import { VoiceLiveCall } from '../lib/engines/voicelive.js';
import { baseEnv } from './helpers.mjs';

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const until = async (fn, ms = 3000) => {
    const end = Date.now() + ms;
    while (Date.now() < end) { if (fn()) return; await sleep(10); }
    throw new Error('timeout waiting for condition');
};

/** TTS fake: the PCM carries the text, so the test can read what Mida «said». 2 bytes per char. */
const sayPcm = (text, bytes = 128) => Buffer.from(`${text}|`.padEnd(Math.max(bytes / 2, text.length + 1), ' '), 'utf16le');

function harness(envOver = {}, {
    platformReply = async () => ({ reply: 'Tem **2** processos em análise.' }),
    pcmBytes = 128,
    lookupReply = async () => ({ match: 'one', call_ref: 'R'.repeat(40), can_verify: true }),
    verifyReply = async ({ digits }) => (digits === '8913' ? { verified: true, tries_left: 0, locked: false } : { verified: false, tries_left: 1, locked: false }),
} = {}) {
    const env = { ...baseEnv(), CALLS_ALLOW_HTTP: '1', ...envOver };
    const cfg = loadConfig(env);
    const acsCalls = [];
    const acs = {
        async answer(a) { acsCalls.push({ op: 'answer', ...a }); return { callConnectionId: 'cc-1' }; },
        async reject(a) { acsCalls.push({ op: 'reject', ...a }); },
        async hangUp(id) { acsCalls.push({ op: 'hangup', id }); },
    };
    const recs = [];
    const speech = {
        recognizer(h) { const r = { h, pushed: 0, push() { r.pushed++; }, close() { r.closed = true; } }; recs.push(r); return r; },
        async synth(text) { return sayPcm(text, pcmBytes); },
    };
    const turns = [];
    const client = { lookups: [], verifies: [], turns: [], ends: [] };
    const platform = {
        async turn(t) { turns.push(t); return platformReply(t); },
        async lookup(l) { client.lookups.push(l); return lookupReply(l); },
        async verify(v) { client.verifies.push(v); return verifyReply(v); },
        async clientTurn(t) { client.turns.push(t); return { reply: 'O seu processo está nos bancos.' }; },
        async end(e) { client.ends.push(e); },
    };
    const guard = new CallGuard({ ...cfg });
    const app = createApp({ cfg, acs, platform, speech, guard, log: () => {} });
    return new Promise((resolve) => app.server.listen(0, '127.0.0.1', () => {
        const base = `http://127.0.0.1:${app.server.address().port}`;
        cfg.publicUrl = base; // answer() builds the media URL from this
        resolve({ cfg, app, acs, base, acsCalls, recs, turns, client, guard, close: () => app.shutdown() });
    }));
}

const incoming = (from) => [{ eventType: 'Microsoft.Communication.IncomingCall', data: { from: { kind: 'phoneNumber', rawId: `4:${from}`, phoneNumber: { value: from } }, to: { phoneNumber: { value: '+351210000000' } }, incomingCallContext: `ctx-${from}` } }];
const post = (url, body) => fetch(url, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) });

/** Connect as ACS would, collect what Mida says (decoded from the fake PCM). */
async function connectMedia(transportUrl) {
    const ws = new WebSocket(transportUrl);
    const frames = [];
    ws.on('message', (d) => frames.push(JSON.parse(String(d))));
    await new Promise((res, rej) => { ws.on('open', res); ws.on('error', rej); });
    ws.send(JSON.stringify({ kind: 'AudioMetadata', audioMetadata: { encoding: 'PCM', sampleRate: 16000, channels: 1, length: 640 } }));
    const said = () => {
        const text = Buffer.concat(frames.filter((f) => f.Kind === 'AudioData').map((f) => Buffer.from(f.AudioData.Data, 'base64'))).toString('utf16le');
        return text.split('|').map((s) => s.trim()).filter(Boolean);
    };
    return { ws, frames, said };
}

test('webhook token and Event Grid handshake', async () => {
    const h = await harness();
    try {
        assert.equal((await post(`${h.base}/acs/incoming?token=wrong`, [])).status, 401);
        const v = await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, [{ eventType: 'Microsoft.EventGrid.SubscriptionValidationEvent', data: { validationCode: 'abc' } }]);
        assert.deepEqual(await v.json(), { validationResponse: 'abc' });
        assert.equal((await fetch(`${h.base}/healthz`)).status, 200);
    } finally { await h.close(); }
});

test('a number outside the allowlist is rejected, never answered', async () => {
    const h = await harness();
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351911111111'));
        await until(() => h.acsCalls.length === 1);
        assert.equal(h.acsCalls[0].op, 'reject');
        assert.equal(h.acsCalls[0].reason, 'forbidden');
        assert.equal(h.app.calls.size, 0);
    } finally { await h.close(); }
});

test('allowlisted call: greeting, PIN, a platform turn read aloud as plain speech, goodbye + hang up', async () => {
    const h = await harness();
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const ans = h.acsCalls.find((c) => c.op === 'answer');
        assert.match(ans.transportUrl, /^ws:\/\/127\.0\.0\.1:\d+\/media\/[\w-]+\?token=[\w-]{20,}$/);
        assert.equal(ans.sampleRate, 16000);

        // A wrong per-call token cannot attach to the media stream.
        const bad = new WebSocket(ans.transportUrl.replace(/token=.*/, 'token=nope'));
        const outcome = await new Promise((r) => {
            bad.on('unexpected-response', (_req, res) => r(`http ${res.statusCode}`));
            bad.on('open', () => { bad.terminate(); r('open'); });
            bad.on('error', () => r('error'));
        });
        assert.equal(outcome, 'http 401', 'a wrong per-call token is refused at the upgrade');

        const m = await connectMedia(ans.transportUrl);
        await until(() => m.said().length >= 1);
        assert.equal(m.said()[0], `${h.cfg.greeting} ${LINES.askPin}`, 'first words: who she is, then the PIN');
        const rec = h.recs[0];
        m.ws.send(JSON.stringify({ kind: 'AudioData', audioData: { data: Buffer.alloc(640).toString('base64') } }));
        await until(() => rec.pushed === 1);

        // Before the PIN nothing reaches the platform; a phrase without digits re-asks, no try spent.
        rec.h.onFinal('quantos processos tenho');
        await until(() => m.said().includes(LINES.askPin));
        assert.equal(h.turns.length, 0);
        rec.h.onFinal('123123'); // one real wrong try
        await until(() => m.said().includes(LINES.pinRetry));

        rec.h.onFinal('quatro, oito, dois, um, nove, três');
        await until(() => m.said().includes(LINES.pinOk));

        rec.h.onFinal('Quantos processos tenho em análise?');
        await until(() => m.said().includes('Tem 2 processos em análise.'));
        assert.deepEqual(h.turns.map((t) => [t.account, t.text]), [['+351912345678', 'Quantos processos tenho em análise?']]);

        rec.h.onFinal('Obrigado, adeus.');
        await until(() => h.acsCalls.some((c) => c.op === 'hangup'));
        assert.ok(m.said().includes(LINES.bye));
        assert.equal(h.acsCalls.find((c) => c.op === 'hangup').id, 'cc-1');

        const metrics = fs.readFileSync(path.join(h.cfg.dataDir, 'metrics.jsonl'), 'utf8');
        assert.doesNotMatch(metrics, /912345678|processos/, 'metrics hold no number and no transcript');
        const turn = metrics.split('\n').filter(Boolean).map((l) => JSON.parse(l)).find((r) => r.kind === 'turn');
        assert.ok(Number.isFinite(turn.first_audio_ms) && Number.isFinite(turn.platform_ms));
        m.ws.close();
        await until(() => h.guard.state.seconds >= 0 && fs.existsSync(path.join(h.cfg.dataDir, 'usage.json')));
    } finally { await h.close(); }
});

test('two wrong PINs end the call; a second call while one is active hears busy', async () => {
    const h = await harness({ CALLS_MAX_CONCURRENT: '1' });
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351966000111'));
        await until(() => h.acsCalls.some((c) => c.op === 'reject'));
        assert.equal(h.acsCalls.find((c) => c.op === 'reject').reason, 'busy');

        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1);
        h.recs[0].h.onFinal('111111');
        h.recs[0].h.onFinal('222222');
        await until(() => h.acsCalls.some((c) => c.op === 'hangup'));
        assert.ok(m.said().includes(LINES.pinFail));
        assert.equal(h.turns.length, 0);
        m.ws.close();
    } finally { await h.close(); }
});

test('barge-in: the caller talking over Mida sends StopAudio', async () => {
    const long = 'Uma resposta comprida. '.repeat(80);
    // 1 s of audio per utterance: Mida is still speaking when the caller cuts in.
    const h = await harness({}, { platformReply: async () => ({ reply: long }), pcmBytes: 32000 });
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1);
        const rec = h.recs[0];
        rec.h.onFinal('482193');
        rec.h.onFinal('conta-me tudo');
        await until(() => h.turns.length === 1);
        await sleep(200);
        rec.h.onPartial('ok'); // two letters: noise, not a barge-in
        rec.h.onPartial('espera');
        await until(() => m.frames.some((f) => f.Kind === 'StopAudio'));
        assert.equal(m.frames.filter((f) => f.Kind === 'StopAudio').length, 1);
        m.ws.close();
    } finally { await h.close(); }
});

test('platform down: Mida says the fallback line, the call goes on', async () => {
    const h = await harness({}, { platformReply: async () => { throw new Error('platform error assistant_failed'); } });
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1);
        h.recs[0].h.onFinal('482193');
        h.recs[0].h.onFinal('e a agenda?');
        await until(() => m.said().includes(LINES.error));
        assert.equal(h.acsCalls.filter((c) => c.op === 'hangup').length, 0);
        m.ws.close();
    } finally { await h.close(); }
});

test('daily cap: under 30 s left today, the next call is rejected', async () => {
    const h = await harness({ CALLS_DAILY_MINUTES: '1', CALLS_MAX_CALL_SECONDS: '30' });
    try {
        h.guard.record(58); // 58 s used of 60: 2 s left < 30 → refused
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.length === 1);
        assert.equal(h.acsCalls[0].op, 'reject');
    } finally { await h.close(); }
});

test('voicelive: platform tool refused until the PIN tool matched; tool output goes back', async () => {
    const sent = [];
    const handlers = {};
    const socket = { send: (s) => sent.push(JSON.parse(s)), close() {}, on: (ev, fn) => { handlers[ev] = fn; } };
    const turns = [];
    const metrics = [];
    const cfg = loadConfig({ ...baseEnv(), CALLS_ENGINE: 'voicelive', VOICELIVE_ENDPOINT: 'https://vl.example.test', VOICELIVE_KEY: 'k' });
    let hung = 0;
    const call = new VoiceLiveCall({
        cfg, callId: 'c1', number: '+351912345678', pin: '482193', budgetSeconds: 120, guard: { pinFailed: () => false },
        player: { speaking: false, play: async () => {}, stop: () => true },
        platform: { turn: async (t) => { turns.push(t); return { reply: '**Dois** processos.' }; } },
        openSocket: (url, headers) => { assert.match(url, /^wss:\/\/vl\.example\.test\/voice-live\/realtime\?api-version=2025-10-01&model=gpt-realtime$/); assert.equal(headers['api-key'], 'k'); return socket; },
        hangUp: () => { hung++; }, log: () => {}, metric: (r) => metrics.push(r),
        setTimer: setTimeout, clearTimer: clearTimeout, now: Date.now,
    });
    call.start();
    handlers.open();
    assert.equal(sent[0].type, 'session.update');
    assert.match(sent[0].session.instructions, /assistente virtual da L&F/);
    assert.deepEqual(sent[0].session.tools.map((t) => t.name), ['verificar_codigo', 'perguntar_plataforma', 'terminar_chamada']);
    const out = () => JSON.parse(sent.filter((s) => s.type === 'conversation.item.create').at(-1).item.output);
    await call.onEvent(JSON.stringify({ type: 'response.function_call_arguments.done', call_id: 't1', name: 'perguntar_plataforma', arguments: '{"pergunta":"processos"}' }));
    assert.match(out().erro, /não foi verificado/);
    assert.equal(turns.length, 0);
    await call.onEvent(JSON.stringify({ type: 'response.function_call_arguments.done', call_id: 't2', name: 'verificar_codigo', arguments: '{"codigo":"4 8 2 1 9 3"}' }));
    assert.equal(out().ok, true);
    await call.onEvent(JSON.stringify({ type: 'response.function_call_arguments.done', call_id: 't3', name: 'perguntar_plataforma', arguments: '{"pergunta":"processos"}' }));
    assert.equal(out().resposta, 'Dois processos.');
    assert.equal(turns[0].account, '+351912345678');
    call.close();
    assert.equal(hung, 0);
});

test('MED-1: a spoofer calling again and again is locked out after 3 wrong PINs; MED-2: another number\'s PIN does not open this one', async () => {
    const h = await harness();
    try {
        const call = async () => {
            const before = h.acsCalls.length;
            await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
            await until(() => h.acsCalls.length > before);
            return h.acsCalls.at(-1);
        };
        // Calls 1 and 2: one wrong try each (call 1 uses the OTHER tester's PIN, 771204), then hang up:
        // the per-call limit of 2 is never reached, which is how a spoofer would go about it.
        const oneWrongTry = async (i, code) => {
            const a = await call();
            assert.equal(a.op, 'answer', `call ${i + 1} answered`);
            const m = await connectMedia(a.transportUrl);
            await until(() => h.recs.length === i + 1);
            h.recs[i].h.onFinal(code);
            return m;
        };
        for (const [i, code] of ['771204', '000000'].entries()) {
            const m = await oneWrongTry(i, code);
            await until(() => m.said().includes(LINES.pinRetry));
            m.ws.close();
            await until(() => [...h.app.calls.values()].every((c) => c.ended));
        }
        // Call 3: its FIRST wrong try is the 3rd of the day → the call ends and the number is locked.
        const hangupsBefore = h.acsCalls.filter((x) => x.op === 'hangup').length;
        const m = await oneWrongTry(2, '123456');
        await until(() => h.acsCalls.filter((x) => x.op === 'hangup').length > hangupsBefore);
        assert.ok(m.said().includes(LINES.pinFail));
        m.ws.close();
        await until(() => [...h.app.calls.values()].every((c) => c.ended));
        // Call 4: refused before answering, nothing processed.
        const a = await call();
        assert.equal(a.op, 'reject');
        assert.equal(h.turns.length, 0);
    } finally { await h.close(); }
});

test('LOW-3: minutes are written to disk while the call runs, the end adds only the rest', async () => {
    const h = await harness();
    h.cfg.usageFlushMs = 300;
    try {
        const usage = () => { try { return JSON.parse(fs.readFileSync(path.join(h.cfg.dataDir, 'usage.json'), 'utf8')).seconds; } catch { return 0; } };
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1);
        const c = [...h.app.calls.values()][0];
        c.connectedAt -= 40_000; // the call has been going for 40 s
        await until(() => usage() >= 40, 2000);
        const during = usage();
        m.ws.close();
        await until(() => c.ended);
        assert.ok(usage() - during <= 2, `end of call adds only the unrecorded rest (${during} → ${usage()})`);
    } finally { await h.close(); }
});

test('LOW-1 voicelive: after the 2nd wrong PIN no 3rd code is checked and no platform turn runs', async () => {
    const sent = [];
    const handlers = {};
    const socket = { send: (s) => sent.push(JSON.parse(s)), close() {}, on: (ev, fn) => { handlers[ev] = fn; } };
    const turns = [];
    const cfg = loadConfig({ ...baseEnv(), CALLS_ENGINE: 'voicelive', VOICELIVE_ENDPOINT: 'https://vl.example.test', VOICELIVE_KEY: 'k' });
    const failures = [];
    const call = new VoiceLiveCall({
        cfg, callId: 'c2', number: '+351912345678', pin: '482193', budgetSeconds: 120,
        guard: { pinFailed: (n) => { failures.push(n); return false; } },
        player: { speaking: false, play: async () => {}, stop: () => true },
        platform: { turn: async (t) => { turns.push(t); return { reply: 'x' }; } },
        openSocket: () => socket, hangUp: () => {}, log: () => {}, metric: () => {},
        setTimer: setTimeout, clearTimer: clearTimeout, now: Date.now,
    });
    call.start();
    handlers.open();
    const tool = (id, name, a) => call.onEvent(JSON.stringify({ type: 'response.function_call_arguments.done', call_id: id, name, arguments: JSON.stringify(a) }));
    await tool('a', 'verificar_codigo', { codigo: '111111' });
    await tool('b', 'verificar_codigo', { codigo: '222222' });
    const outputs = () => sent.filter((s) => s.type === 'conversation.item.create').length;
    assert.equal(outputs(), 2);
    await tool('c', 'verificar_codigo', { codigo: '482193' });
    await tool('d', 'perguntar_plataforma', { pergunta: 'processos' });
    assert.equal(outputs(), 2, 'tools ignored once the call is ending');
    assert.equal(call.verified, false);
    assert.equal(turns.length, 0);
    assert.deepEqual(failures, ['+351912345678', '+351912345678'], 'each wrong PIN is counted on disk');
    call.close();
});

test('a2 MED-1: when the worker ends a call itself (media drop, no media, shutdown) the ACS leg is hung up', async () => {
    const h = await harness();
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1);
        m.ws.terminate(); // the media socket drops mid-call
        await until(() => h.acsCalls.some((c) => c.op === 'hangup' && c.id === 'cc-1'));
        // No media ever: the answered call is hung up when the 60 s wait expires.
        await until(() => [...h.app.calls.values()].every((c) => c.ended));
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351966000111'));
        await until(() => h.acsCalls.filter((c) => c.op === 'answer').length === 2);
        const before = h.acsCalls.filter((c) => c.op === 'hangup').length;
        const [id] = [...h.app.calls.entries()].find(([, c]) => !c.ended);
        h.app.endCall(id, 'no_media');
        await until(() => h.acsCalls.filter((c) => c.op === 'hangup').length === before + 1);
        // ACS said it is over: no second hang-up.
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
        await until(() => h.acsCalls.filter((c) => c.op === 'answer').length === 3);
        const [id3] = [...h.app.calls.entries()].find(([, c]) => !c.ended);
        const n = h.acsCalls.filter((c) => c.op === 'hangup').length;
        h.app.endCall(id3, 'disconnected');
        await sleep(50);
        assert.equal(h.acsCalls.filter((c) => c.op === 'hangup').length, n);
    } finally { await h.close(); }
});

test('a2 MED-2: barge-in stops the WHOLE reply, not only the sentence playing; the next turn plays again', async () => {
    const { CascadeCall } = await import('../lib/engines/cascade.js');
    const cfg = loadConfig(baseEnv());
    const played = [];
    let speaking = false;
    let release = null;
    const player = {
        get speaking() { return speaking; },
        play: (pcm) => { played.push(pcm.toString()); speaking = true; return new Promise((r) => { release = () => { speaking = false; r(); }; }); },
        stop: () => { const was = speaking; release?.(); return was; },
    };
    const call = new CascadeCall({
        cfg, callId: 'b', number: '+351912345678', pin: '482193', guard: { pinFailed: () => false }, budgetSeconds: 120,
        player, speech: { recognizer: () => ({ push() {}, close() {} }), synth: async (t) => Buffer.from(t) },
        platform: { turn: async () => ({ reply: 'Primeira frase bem comprida aqui. Segunda frase bem comprida aqui. Terceira frase bem comprida aqui.' }) },
        hangUp: () => {}, log: () => {}, metric: () => {}, setTimer: setTimeout, clearTimer: clearTimeout, now: Date.now,
    });
    call.state = 'open';
    call.onFinal('conta-me');
    await until(() => played.includes('Primeira frase bem comprida aqui.'));
    call.onPartial('espera aí');
    await sleep(50);
    assert.deepEqual(played, ['Primeira frase bem comprida aqui.'], 'sentences 2 and 3 never play');
    call.onFinal('e a agenda?');
    await until(() => played.length === 2);
    assert.equal(played[1], 'Primeira frase bem comprida aqui.', 'the next turn speaks again');
    release();
    call.close();
});

test('a2 LOW-5 voicelive: a silent line is hung up', async () => {
    const handlers = {};
    const cfg = loadConfig({ ...baseEnv(), CALLS_ENGINE: 'voicelive', VOICELIVE_ENDPOINT: 'https://vl.example.test', VOICELIVE_KEY: 'k', CALLS_SILENCE_HANGUP_SECONDS: '1' });
    let t = 0;
    const timers = [];
    let hung = 0;
    const call = new VoiceLiveCall({
        cfg, callId: 's', number: '+351912345678', pin: '482193', guard: { pinFailed: () => false }, budgetSeconds: 120,
        player: { speaking: false, play: async () => {}, stop: () => false },
        platform: { turn: async () => ({ reply: 'x' }) },
        openSocket: () => ({ send() {}, close() {}, on: (ev, fn) => { handlers[ev] = fn; } }),
        hangUp: () => { hung++; }, log: () => {}, metric: () => {},
        setTimer: (fn, ms) => { timers.push({ fn, at: t + ms }); return timers.length; }, clearTimer: () => {}, now: () => t,
    });
    call.start();
    handlers.open();
    for (let i = 0; i < 5 && !hung; i++) { t += 1000; const due = timers.splice(0).filter((x) => x.at <= t); for (const x of due) x.fn(); }
    assert.equal(hung, 1);
});

// ── LF-101089: clients and several calls at once ─────────────────────────────

const CLIENT_ENV = { CALLS_CLIENTS_ENABLED: '1' };

test('LF-101089 clients off: a number outside the allowlist is rejected and the platform is never asked', async () => {
    const h = await harness();
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351939999999'));
        await until(() => h.acsCalls.length === 1);
        assert.equal(h.acsCalls[0].op, 'reject');
        assert.equal(h.client.lookups.length, 0);
    } finally { await h.close(); }
});

test('LF-101089 client call: lookup before answering, NIF digits to the platform, client turns, end on hang-up', async () => {
    const h = await harness(CLIENT_ENV);
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351939999999'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        assert.deepEqual(h.client.lookups, [{ account: '+351939999999' }], 'looked up before the answer');
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => m.said().length >= 1);
        assert.equal(m.said()[0], `${h.cfg.greeting} ${LINES.askNif}`, 'greeting says nothing about a process');
        const rec = h.recs[0];

        rec.h.onFinal('não sei'); // no digits: asked again, nothing sent
        await until(() => m.said().filter((l) => l === LINES.askNif).length === 1);
        assert.equal(h.client.verifies.length, 0);
        rec.h.onFinal('Em que ponto está o meu processo?');
        await until(() => m.said().filter((l) => l === LINES.askNif).length === 2);
        assert.equal(h.client.turns.length, 0, 'no turn before the check is over');

        rec.h.onFinal('oito nove um três');
        await until(() => m.said().includes(LINES.pinOk));
        assert.deepEqual(h.client.verifies, [{ account: '+351939999999', callRef: 'R'.repeat(40), digits: '8913' }]);

        rec.h.onFinal('Em que ponto está?');
        await until(() => m.said().includes('O seu processo está nos bancos.'));
        assert.deepEqual(h.client.turns.map((t) => [t.callRef, t.text]), [['R'.repeat(40), 'Em que ponto está?']]);
        assert.equal(h.turns.length, 0, 'a client never reaches the staff doorway');

        rec.h.onFinal('Obrigado, adeus.');
        await until(() => h.client.ends.length === 1);
        assert.deepEqual(h.client.ends, [{ account: '+351939999999', callRef: 'R'.repeat(40) }]);
        const metrics = fs.readFileSync(path.join(h.cfg.dataDir, 'metrics.jsonl'), 'utf8');
        assert.doesNotMatch(metrics, /939999999|8913|processo/, 'no number, digits or transcript in metrics');
        m.ws.close();
    } finally { await h.close(); }
});

test('LF-101089 client: wrong NIF twice → general answers only, the call goes on', async () => {
    let n = 0;
    const h = await harness(CLIENT_ENV, { verifyReply: async () => ({ verified: false, tries_left: n++ === 0 ? 1 : 0, locked: false }) });
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351939999999'));
        await until(() => h.acsCalls.some((c) => c.op === 'answer'));
        const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
        await until(() => h.recs.length === 1 && m.said().length >= 1);
        h.recs[0].h.onFinal('um dois três quatro');
        await until(() => m.said().includes(LINES.nifRetry));
        h.recs[0].h.onFinal('cinco seis sete oito');
        await until(() => m.said().includes(LINES.nifFail));
        assert.ok(!h.acsCalls.some((c) => c.op === 'hangup'), 'not hung up');
        h.recs[0].h.onFinal('Como funciona um crédito habitação?');
        await until(() => h.client.turns.length === 1);
        m.ws.close();
    } finally { await h.close(); }
});

test('LF-101089 client: the platform off or unreachable at lookup → not answered', async () => {
    const h = await harness(CLIENT_ENV, { lookupReply: async () => { throw new Error('platform error not_configured'); } });
    try {
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351939999999'));
        await until(() => h.acsCalls.length === 1);
        assert.equal(h.acsCalls[0].op, 'reject');
        assert.equal(h.acsCalls[0].reason, 'forbidden');
        assert.equal(h.app.calls.size, 0);
    } finally { await h.close(); }
});

test('LF-101089 concurrency: CALLS_MAX_CONCURRENT calls are answered at once, the next hears busy', async () => {
    const h = await harness(CLIENT_ENV);
    try {
        for (const n of ['+351912345678', '+351939999991', '+351939999992']) {
            await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming(n));
        }
        await until(() => h.acsCalls.filter((c) => c.op === 'answer').length === 3);
        await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351939999993'));
        await until(() => h.acsCalls.some((c) => c.op === 'reject'));
        assert.equal(h.acsCalls.find((c) => c.op === 'reject').reason, 'busy');
        // Full before the lookup: the platform never even opens a call for the 4th caller.
        assert.ok(!h.client.lookups.some((l) => l.account === '+351939999993'));
        const tokens = new Set(h.acsCalls.filter((c) => c.op === 'answer').map((c) => new URL(c.transportUrl).searchParams.get('token')));
        assert.equal(tokens.size, 3, 'each call has its own media token');
    } finally { await h.close(); }
});

test('shutdown: live calls are hung up and awaited, new calls hear busy, /healthz is 503 meanwhile', async () => {
    const h = await harness();
    await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
    await until(() => h.acsCalls.some((c) => c.op === 'answer'));
    const m = await connectMedia(h.acsCalls.find((c) => c.op === 'answer').transportUrl);
    await until(() => h.recs.length === 1);
    let release;
    const hungUp = [];
    h.acs.hangUp = (id) => new Promise((r) => { release = () => { hungUp.push(id); r(); }; });
    let done = false;
    const stopped = h.app.shutdown().then(() => { done = true; });
    await until(() => release);
    assert.equal((await fetch(`${h.base}/healthz`)).status, 503);
    await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351966000111'));
    await until(() => h.acsCalls.some((c) => c.op === 'reject'));
    assert.equal(h.acsCalls.find((c) => c.op === 'reject').reason, 'busy');
    await sleep(50);
    assert.equal(done, false, 'shutdown waits for the ACS hang-up');
    release();
    await stopped;
    assert.deepEqual(hungUp, ['cc-1']);
    m.ws.terminate();
});

test('shutdown: a call still being answered is hung up once answer() resolves', async () => {
    const h = await harness();
    let release;
    h.acs.answer = (a) => new Promise((r) => { h.acsCalls.push({ op: 'answer', ...a }); release = () => r({ callConnectionId: 'cc-1' }); });
    await post(`${h.base}/acs/incoming?token=${h.cfg.webhookToken}`, incoming('+351912345678'));
    await until(() => release);
    let done = false;
    const stopped = h.app.shutdown().then(() => { done = true; });
    await sleep(50);
    assert.equal(done, false, 'shutdown waits for the in-flight answer');
    assert.equal(h.acsCalls.some((c) => c.op === 'hangup'), false);
    release();
    await stopped;
    assert.deepEqual(h.acsCalls.filter((c) => c.op === 'hangup').map((c) => c.id), ['cc-1']);
});
