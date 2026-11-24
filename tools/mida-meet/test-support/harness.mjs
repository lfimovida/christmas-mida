// Test harness: a worker wired to fake Recall / Azure (no network to either), a fake platform that
// records callbacks, and helpers. Env is set BEFORE lib/config.js is imported (dynamic imports below).
// Lives outside test/ because Node 20's `node --test test/` runs every .mjs under a test/ directory.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import http from 'node:http';
import crypto from 'node:crypto';
import WebSocket from 'ws';

export const WORKER_TOKEN = 'test-worker-token-not-a-secret';
export const WEBHOOK_SECRET = `whsec_${Buffer.from('test-webhook-secret-not-a-secret').toString('base64')}`;

export function signedRecallHeaders(body = '', { id = `msg_${crypto.randomUUID()}`, timestamp = Math.floor(Date.now() / 1000) } = {}) {
    const key = Buffer.from(WEBHOOK_SECRET.slice(6), 'base64');
    const signature = crypto.createHmac('sha256', key).update(`${id}.${timestamp}.`).update(body).digest('base64');
    return { 'webhook-id': id, 'webhook-timestamp': String(timestamp), 'webhook-signature': `v1,${signature}` };
}

const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'mida-meet-test-'));
Object.assign(process.env, {
    MIDA_MEET_WORKER_TOKEN: WORKER_TOKEN,
    WEBHOOK_SECRET,
    DATA_DIR: dataDir,
    ASSETS_DIR: path.join(dataDir, 'assets'),
    PUBLIC_URL: 'http://localhost:3000',
    MIDA_MEET_ALLOW_UNSIGNED_RECALL: '1',
    MIDA_MEET_POLL_MS: '0',
    MIDA_MEET_CALLBACK_BATCH_MS: '20',
    MIDA_MEET_CALLBACK_RETRY_MS: '20',
    MIDA_MEET_CALLBACK_RETRY_MAX_MS: '200',
    MIDA_MEET_CALLBACK_TIMEOUT_MS: '2000',
    MIDA_MEET_TRANSCRIPT_WAIT_MS: '600000',
    RECALL_CAPACITY_RETRIES: '1',
    MIDA_MEET_ALLOW_HTTP: '1', // the fake platform listens on http://127.0.0.1
    MIDA_MEET_MAX_MEETINGS: '50',
    MIDA_MEET_AUTO_CAPTURE: '0', // suites drive «Pedir verificação» themselves; the automatic start has its own tests
    MIDA_MEET_HOLDING_AFTER_MS: '0', // LF-101022: suites assert exact spoken lines; holding-line.test.mjs turns it on
});
for (const k of ['RECALL_API_KEY', 'MIDA_AZURE_API_KEY', 'MIDA_SPEECH_KEY', 'MIDA_MEET_LEGACY_ADMIN', 'MIDA_MEET_INVITES', 'RECALL_BASE']) delete process.env[k];

export const dataDirPath = dataDir;
export const lib = {
    config: await import('../lib/config.js'),
    app: await import('../lib/app.js'),
    meeting: await import('../lib/meeting.js'),
    outbox: await import('../lib/outbox.js'),
    store: await import('../lib/store.js'),
};

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

export async function waitFor(fn, { timeout = 10000, every = 20, what = 'condition' } = {}) {
    const t0 = Date.now();
    for (;;) {
        const v = await fn();
        if (v) return v;
        if (Date.now() - t0 > timeout) throw new Error(`timed out waiting for ${what}`);
        await sleep(every);
    }
}

// ---------- fake Recall ----------
export function fakeRecall({ failCreate = false, gate = null, deleteMediaStatus = null } = {}) {
    let n = 0;
    const bots = new Map();
    const calls = { create: [], leave: [], delete: [], chat: [], start: [], stop: [], deleteMedia: [] };
    const statusChange = (code) => ({ code, sub_code: null, created_at: new Date().toISOString() });
    return {
        bots, calls,
        async createBot(payload) {
            calls.create.push(payload);
            if (gate) await gate; // hold the create (like Recall's 507 capacity wait)
            if (failCreate) throw Object.assign(new Error('Recall POST /bot/ -> 400: fake failure'), { status: 400 });
            const id = `bot-${++n}-${payload.metadata.sid.slice(0, 6)}`;
            bots.set(id, { id, metadata: structuredClone(payload.metadata), status_changes: [statusChange('ready')], recordings: [] });
            return bots.get(id);
        },
        async getBot(id) {
            const b = bots.get(id);
            if (!b) throw Object.assign(new Error(`Recall GET /bot/${id}/ -> 404`), { status: 404 });
            return structuredClone(b);
        },
        async startRecording(id, body) {
            calls.start.push({ id, body });
            bots.get(id).status_changes.push(statusChange('in_call_recording'));
        },
        async stopRecording(id) {
            calls.stop.push(id);
            bots.get(id).status_changes.push(statusChange('in_call_not_recording'));
        },
        async deleteBot(id) { calls.delete.push(id); },
        async deleteMedia(id) {
            calls.deleteMedia.push(id);
            const status = typeof deleteMediaStatus === 'function' ? deleteMediaStatus(id) : deleteMediaStatus;
            if (status) throw Object.assign(new Error(`Recall POST /bot/${id}/delete_media/ -> ${status}`), { status });
        },
        async leaveCall(id) { calls.leave.push(id); },
        async sendChat(id, message) { calls.chat.push({ id, message }); },
        forget(id) { bots.delete(id); },
        setStatus(id, code) { bots.get(id).status_changes.push(statusChange(code)); },
        setMedia(id, { transcriptUrl = null, videoUrl = null, audioUrl = null }) {
            bots.get(id).recordings = [{ media_shortcuts: {
                transcript: transcriptUrl ? { status: { code: 'done' }, data: { download_url: transcriptUrl } } : null,
                video_mixed: videoUrl ? { data: { download_url: videoUrl } } : null,
                audio_mixed: audioUrl ? { format: 'mp3', data: { download_url: audioUrl } } : null,
            } }];
        },
    };
}

// ---------- fake Azure ----------
/** Deterministic stand-in for Azure OpenAI: recognises each prompt the worker sends by its system text. */
export function fakeChat() {
    const calls = [];
    const fn = async (messages, { json = false, onUsage = null } = {}) => {
        const sys = messages[0].content, user = messages.at(-1).content;
        calls.push({ sys: sys.slice(0, 60), user });
        onUsage?.(10);
        if (sys.includes('Decida se a frase é dirigida')) return { addressed: true };
        if (sys.includes('Só intervém por escrito')) return { speak: false, confidence: 0 };
        if (sys.includes('Escreva notas de reunião')) {
            const lines = user.split('<transcricao>\n')[1].split('\n</transcricao>')[0].split('\n').filter(Boolean);
            const instante = (l) => /^\[(\d+:\d+)\]/.exec(l)?.[1] ?? null;
            const texto = (l) => l.replace(/^\[\d+:\d+\] [^:]+: /, '');
            return { resumo: lines.join(' '), decisoes: lines.filter((l) => /decidido/i.test(l)).map((l) => ({ texto: texto(l), instante: instante(l) })),
                tarefas: lines.filter((l) => /rever/i.test(l)).map((l) => ({ tarefa: texto(l), responsavel: null, prazo: null, instante: instante(l) })), questoes_em_aberto: [] };
        }
        if (sys.includes('Anote TUDO')) {
            const lines = user.split('Transcrição:\n')[1].split('\n').filter(Boolean);
            return { temas: lines, decisoes: lines.filter((l) => /decidido/i.test(l)), tarefas: [], questoes_em_aberto: [] };
        }
        if (sys.includes('Escreva a ata')) {
            const notes = JSON.parse(user.split('Notas por bloco (JSON):\n')[1]);
            return {
                titulo: 'Ata de teste', participantes: [], resumo: notes.flatMap((b) => b.temas).join(' '),
                decisoes: notes.flatMap((b) => b.decisoes), tarefas: [{ tarefa: 'rever', responsavel: null, prazo: null }], questoes_em_aberto: [],
            };
        }
        const q = /dirigiu-se a si: "([^"]*)"/.exec(user)?.[1] ?? '?';
        return json ? {} : `Resposta: ${q}`;
    };
    fn.calls = calls;
    return fn;
}

export const fakeTts = async (text) => ({ audio: Buffer.from(`mp3:${text}`), visemes: [[0, 1], [100, 2]] });

/**
 * Fake streaming STT. A recorded stream's audio frames are silence, except "phrase" frames that start
 * with MARKER followed by the UTF-8 text the speaker said: the fake recognises exactly that, with the
 * offset/duration Azure would report (16 kHz mono S16LE = 32 bytes per ms).
 */
export const MARKER = Buffer.from('\0PHRASE\0');
export function fakeRecognizerFactory() {
    const created = [];
    const factory = ({ onFinal, language }) => {
        let bytes = 0;
        const r = {
            language, pushed: 0, closed: false,
            push(buf) {
                const before = bytes;
                bytes += buf.length;
                r.pushed += buf.length;
                if (buf.subarray(0, MARKER.length).equals(MARKER)) {
                    const text = buf.subarray(MARKER.length).toString('utf8').replace(/\0+$/, '');
                    setImmediate(() => onFinal({ text, offsetSec: before / 32000, durationSec: buf.length / 32000 }));
                }
            },
            close() { r.closed = true; },
        };
        created.push(r);
        return r;
    };
    factory.created = created;
    return factory;
}

export function fakeDeps(overrides = {}) {
    return {
        syntheticOnly: true,
        recall: fakeRecall(),
        chat: fakeChat(),
        tts: fakeTts,
        createRecognizer: fakeRecognizerFactory(),
        searchKb: async () => [],
        generateReport: lib.meeting.defaultDeps().generateReport,
        fetchMedia: async () => new Response('not found', { status: 404 }),
        // Keep all delivery synthetic: localhost reaches fakePlatform, while
        // validation-only external URLs receive a local success response.
        fetchCallback: async (url, options) => {
            const host = new URL(url).hostname;
            return host === '127.0.0.1' || host === 'localhost'
                ? fetch(url, options)
                : new Response('{"ok":true}', { status: 200 });
        },
        ...overrides,
    };
}

// ---------- fake platform (callback receiver) ----------
export async function fakePlatform({ failFirst = 0, status = 500, failWhen = null } = {}) {
    const received = [];
    const attempts = [];
    let failures = failFirst;
    const server = http.createServer((req, res) => {
        let body = '';
        req.on('data', (c) => { body += c; });
        req.on('end', () => {
            const rec = { path: new URL(req.url, 'http://synthetic.local').pathname, auth: req.headers.authorization, delivery: req.headers['x-mida-meet-delivery'], body: JSON.parse(body || '{}') };
            attempts.push(rec);
            const forced = failWhen ? failWhen(rec) : 0;
            if (forced) {
                res.writeHead(forced).end('nope');
                return;
            }
            if (failures > 0) {
                failures--;
                res.writeHead(status).end('nope');
                return;
            }
            received.push(rec);
            res.writeHead(200, { 'content-type': 'application/json' }).end('{"ok":true}');
        });
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    const base = `http://127.0.0.1:${server.address().port}`;
    const events = (uuid, kind) => received.filter((r) => r.path.endsWith('/events') && r.body.uuid === uuid)
        .flatMap((r) => r.body.events).filter((e) => !kind || e.kind === kind);
    const of = (uuid, type) => received.filter((r) => r.path.endsWith('/' + type) && r.body.uuid === uuid).map((r) => r.body);
    return {
        base, received, attempts, events, of,
        callbackUrl: (uuid) => `${base}/api/mida-meet/meetings/${uuid}`,
        close: () => new Promise((r) => { server.closeAllConnections?.(); server.close(() => r()); }),
    };
}

// ---------- worker ----------
export async function startWorker(deps = fakeDeps()) {
    const worker = lib.app.createWorker({ deps });
    const port = await worker.listen(0);
    const base = `http://127.0.0.1:${port}`;
    const api = async (method, p, body, token = WORKER_TOKEN) => {
        const headers = { 'content-type': 'application/json' };
        if (token) headers.authorization = `Bearer ${token}`;
        const meeting = /\/api\/meetings\/([^/?]+)/.exec(p)?.[1];
        const decodedMeeting = meeting ? decodeURIComponent(meeting) : null;
        // Follow the worker's persisted generation after a custom-generation
        // create; deterministic fallback is only for a meeting not yet loaded.
        const generation = decodedMeeting
            ? (worker.byUuid(decodedMeeting)?.meta?.generation ?? generationForUuid(decodedMeeting))
            : null;
        let requestBody = body;
        if (generation && method === 'DELETE' && body === undefined) {
            requestBody = { generation };
        }
        if (generation && body && typeof body === 'object' && !Array.isArray(body)
            && !Object.prototype.hasOwnProperty.call(body, 'generation')) {
            requestBody = { ...body, generation };
        }
        let requestPath = p;
        if (generation && method === 'GET' && !/[?&]generation=/.test(p)) {
            requestPath += (p.includes('?') ? '&' : '?') + `generation=${encodeURIComponent(generation)}`;
        }
        const res = await fetch(base + requestPath, { method, headers, body: requestBody ? JSON.stringify(requestBody) : undefined });
        const text = await res.text();
        let json = null;
        try { json = JSON.parse(text); } catch { /* text body */ }
        return { status: res.status, json, text, headers: res.headers };
    };
    return { worker, deps, base, port, api, wsBase: `ws://127.0.0.1:${port}` };
}

export function generationForUuid(uuid) {
    return `00000000-0000-4000-8000-${uuid.replaceAll('-', '').slice(-12)}`;
}

export function createBody(uuid, platform, extra = {}) {
    const generation = extra.generation ?? generationForUuid(uuid);
    return {
        generation,
        uuid, title: `Reunião ${uuid.slice(0, 4)}`, platform: 'zoom', join_url: `https://zoom.us/j/${uuid.slice(0, 8)}`,
        variant: 'web_gpu', language: 'pt-PT', callback_url: `${platform.callbackUrl(uuid)}?generation=${encodeURIComponent(generation)}`, callback_token: `cb-${uuid.slice(0, 8)}`,
        options: { proactive_chat: true, mute: false }, ...extra,
    };
}

/** Connect a fake avatar page for a meeting; it acknowledges every `speak` like the real page does. */
export async function connectAvatar(wsBase, avatarUrl) {
    const u = new URL(avatarUrl);
    const ws = new WebSocket(`${wsBase}/ws/avatar?s=${u.searchParams.get('s')}&t=${u.searchParams.get('t')}`);
    const spoken = [];
    ws.on('message', (raw) => {
        const m = JSON.parse(raw.toString());
        if (m.type === 'speak') {
            spoken.push(m.text);
            ws.send(JSON.stringify({ type: 'ended', id: m.id, outcome: 'completed' }));
        }
    });
    await new Promise((r, j) => { ws.on('open', r); ws.on('error', j); });
    return { ws, spoken };
}

export const uuidFor = (n) => `${String(n).padStart(8, '0')}-aaaa-4bbb-8ccc-${String(n).padStart(12, '0')}`;

// ---------- LF-100584: simulated voices and a fake audio player ----------

/** Recall VAD for one participant: `participant_events.speech_on` / `speech_off`. */
export function vad(m, { id, name }, on, rel = m.lastRel) {
    m.onRecallEvent({ event: `participant_events.speech_${on ? 'on' : 'off'}`, data: { data: { participant: { id, name }, timestamp: { relative: rel } } } });
}

/**
 * A fake avatar page that "plays" each sentence for `playMs` and then acknowledges it, like the real page.
 * A `stop` flushes the current sentence (ended: interrupted). Every message carries its arrival time.
 */
export function fakePlayer(m, { playMs = 300 } = {}) {
    const log = [];
    let current = null;
    let count = 0;
    // playMs may be a function of the sentence number (1-based): a long sentence to interrupt, short others.
    const duration = (msg) => (typeof playMs === 'function' ? playMs(++count, msg) : playMs);
    const ws = { readyState: 1, close() {}, send(raw) {
        const msg = JSON.parse(raw);
        log.push({ ...msg, at: Date.now() });
        if (msg.type === 'speak') {
            if (current) clearTimeout(current.timer);
            const id = msg.id;
            current = { id, timer: setTimeout(() => { current = null; m.onAvatarMessage({ type: 'ended', id, outcome: 'completed' }, ws); }, duration(msg)) };
        }
        if (msg.type === 'stop' && current) {
            clearTimeout(current.timer);
            const { id } = current;
            current = null;
            m.onAvatarMessage({ type: 'ended', id, outcome: 'interrupted' }, ws);
        }
    } };
    m.addAvatar(ws);
    return {
        ws, log,
        spoken: () => log.filter((x) => x.type === 'speak').map((x) => x.text),
        stops: () => log.filter((x) => x.type === 'stop'),
        playing: () => current?.id ?? null,
    };
}

/** fakeTts that records each sentence it synthesises and the abort signal it was given. */
export function recordingTts() {
    const calls = [];
    const fn = async (text, { signal } = {}) => { calls.push({ text, signal }); return fakeTts(text); };
    fn.calls = calls;
    return fn;
}
