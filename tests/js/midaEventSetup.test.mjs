// LF-1737 — a página do evento (jantar de Natal, 27/11): a lista de preparação.
//
// Quem prepara não é uma pessoa nomeada: é quem da L&F lá estiver, num portátil
// que ninguém preparou. Por isso a página não deixa começar antes do tempo:
// «Começar» fica desativado até os passos 1-4 (televisão, internet, som,
// microfone) estarem feitos. E o botão «Vídeo da Mida» só existe quando há um
// vídeo configurado (MIDA_EVENT_FALLBACK_VIDEO_URL vazia = escondido, com a
// frase de que o vídeo também está no portátil).
//
//   node --test tests/js/midaEventSetup.test.mjs
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadComponent, loadModule, renderPage, plain } from './renderPage.mjs';

const { canStart, safeVideoUrl, SETUP_STEPS, nextGuests } = await loadModule('Components/Mida/Event/eventChecklist.js');
const EventSetup = await loadComponent('Components/Mida/Event/EventSetup.jsx');

const NONE = { tv: false, net: false, sound: false, mic: false };
const ALL = { tv: true, net: true, sound: true, mic: true };

const startButton = (html) => {
    const m = html.match(/<button[^>]*data-testid="event-start"[^>]*>/);
    assert.ok(m, 'o botão «Começar» existe');
    return m[0];
};

test('the four checks are tv, internet, sound and microphone, in that order', () => {
    assert.deepEqual(SETUP_STEPS.map((s) => s.key), ['tv', 'net', 'sound', 'mic']);
});

test('canStart needs every one of steps 1-4', () => {
    assert.equal(canStart(NONE), false);
    assert.equal(canStart(ALL), true);
    for (const key of Object.keys(ALL)) {
        assert.equal(canStart({ ...ALL, [key]: false }), false, `sem ${key}`);
    }
    assert.equal(canStart(undefined), false);
    assert.equal(canStart({ ...ALL, mic: 'yes' }), false, 'só true conta');
});

test('«Começar» is disabled until steps 1-4 are done', () => {
    const base = { status: {}, onStep() {}, onStart() {}, fallbackVideoUrl: '' };
    assert.match(startButton(renderPage(EventSetup, { ...base, done: NONE })), /\sdisabled=""/);
    assert.match(startButton(renderPage(EventSetup, { ...base, done: { ...ALL, mic: false } })), /\sdisabled=""/);
    assert.doesNotMatch(startButton(renderPage(EventSetup, { ...base, done: ALL })), /\sdisabled=""/);
});

test('the fallback button is hidden when the URL is empty, shown when it is set', () => {
    const base = { done: NONE, status: {}, onStep() {}, onStart() {} };
    const hidden = plain(renderPage(EventSetup, { ...base, fallbackVideoUrl: '' }));
    assert.doesNotMatch(hidden, /Vídeo da Mida/);
    assert.match(hidden, /também está guardado no portátil/);

    const html = renderPage(EventSetup, { ...base, fallbackVideoUrl: 'https://videos.example.test/mida.mp4' });
    assert.match(plain(html), /Vídeo da Mida/);
    assert.match(html, /href="https:\/\/videos\.example\.test\/mida\.mp4"/);
    assert.match(html, /rel="noopener noreferrer"/);
});

test('safeVideoUrl lets through only http(s) URLs', () => {
    assert.equal(safeVideoUrl('https://x.test/v.mp4'), 'https://x.test/v.mp4');
    assert.equal(safeVideoUrl('http://x.test/v.mp4'), 'http://x.test/v.mp4');
    for (const bad of ['', '   ', null, undefined, 'javascript:alert(1)', '//x.test/v.mp4', 'ftp://x.test/v', '/local.mp4']) {
        assert.equal(safeVideoUrl(bad), '', String(bad));
    }
});

test('nextGuests adds a chip once per name and keeps the latest area', () => {
    let chips = nextGuests([], { name: 'Ana', area: 'Crédito' });
    chips = nextGuests(chips, { name: 'Rui', area: 'Seguros' });
    chips = nextGuests(chips, { name: 'ana', area: 'Crédito Habitação' });
    chips = nextGuests(chips, { name: '  ', area: 'x' });
    chips = nextGuests(chips, null);
    assert.deepEqual(chips, [
        { name: 'ana', area: 'Crédito Habitação' },
        { name: 'Rui', area: 'Seguros' },
    ]);
});

// LF-1737 autonomia (André 24/11: «I won't be there»): o palco recupera sozinho.
const ck = await loadModule('Components/Mida/Event/eventChecklist.js');

test('reconnect backs off 2s, 5s, 10s, then every 15s', () => {
    assert.deepEqual([0, 1, 2, 3, 9].map(ck.reconnectDelay), [2000, 5000, 10000, 15000, 15000]);
});

test('the mic reopens by itself only when it is safe to', () => {
    const base = { stage: true, eventVoice: true, listening: false, speaking: false, loading: false, testing: false, connection: 'ok' };
    assert.equal(ck.shouldReopenMic(base), true);
    for (const [k, v] of [['stage', false], ['eventVoice', false], ['listening', true], ['speaking', true], ['loading', true], ['testing', true], ['connection', 'offline'], ['connection', 'session']]) {
        assert.equal(ck.shouldReopenMic({ ...base, [k]: v }), false, `${k}=${v}`);
    }
});

test('the banner says what to do, and nothing when all is fine', () => {
    assert.equal(ck.connectionBanner('ok'), '');
    assert.match(ck.connectionBanner('offline'), /volta sozinha/);
    assert.match(ck.connectionBanner('offline'), /Vídeo da Mida/);
    assert.match(ck.connectionBanner('session'), /ligação do jantar/);
    assert.equal(ck.isSessionLost(401), true);
    assert.equal(ck.isSessionLost(419), true);
    assert.equal(ck.isSessionLost(500), false);
    assert.equal(ck.isSessionLost(undefined), false);
});

test('the setup page no longer says André hands over a password', () => {
    const html = plain(renderPage(EventSetup, { done: NONE, status: {}, onStep: () => {}, onStart: () => {}, fallbackVideoUrl: 'https://example.test/v.mp4' }));
    assert.doesNotMatch(html, /André/);
    assert.match(html, /não é preciso palavra-passe/);
});

// LF-1737 H1 — a stream that stalls (no bytes, connection still open) is cut, so the
// offline banner and the reconnect probe take over instead of a frozen stage.
const { readEventStream, STREAM_IDLE_MS } = await loadModule('Components/Mida/Event/eventChecklist.js');

test('the idle cut waits out two 429 retries (2 × 30 s) and stays within a minute on the stage', () => {
    assert.equal(STREAM_IDLE_MS, 60000);
});

const stalledFetch = (chunks) => async () => ({
    ok: true, status: 200, headers: { get: () => 'text/event-stream' },
    body: new ReadableStream({
        start(c) { chunks.forEach((t) => c.enqueue(new TextEncoder().encode(t))); /* then nothing, never closed */ },
    }),
});

test('a stream with no bytes for the idle window is cut and rejects', async () => {
    const got = [];
    const started = Date.now();
    await assert.rejects(
        readEventStream(stalledFetch(['event: delta\ndata: {"content":"Olá"}\n\n']), '/x', {}, { idleMs: 60, onText: (t) => got.push(t) }),
        /idle/,
    );
    assert.equal(got.length, 1, 'the bytes that did arrive were read');
    assert.ok(Date.now() - started < 2000, 'cut soon after the idle window');
});

test('bytes keep the stream alive; a normal end resolves', async () => {
    const got = [];
    const fetchImpl = async () => ({
        ok: true, status: 200, headers: { get: () => 'text/event-stream' },
        body: new ReadableStream({
            async start(c) {
                for (const t of ['a', 'b', 'c']) { await new Promise((r) => setTimeout(r, 40)); c.enqueue(new TextEncoder().encode(t)); }
                c.close();
            },
        }),
    });
    await readEventStream(fetchImpl, '/x', {}, { idleMs: 70, onText: (t) => got.push(t) });
    assert.deepEqual(got, ['a', 'b', 'c'], 'each chunk resets the 70 ms timer, so 3 × 40 ms never trips it');
});

test('a fetch that never answers is cut too, and the caller can abort (offline, new turn)', async () => {
    await assert.rejects(readEventStream(() => new Promise(() => {}), '/x', {}, { idleMs: 50, onText: () => {} }), /idle/);
    const controller = new AbortController();
    const p = readEventStream(stalledFetch([]), '/x', {}, { controller, idleMs: 60000, onText: () => {} });
    controller.abort(new Error('offline'));
    await assert.rejects(p, /offline/);
});

test('check() can refuse the response (session lost) before anything is read', async () => {
    await assert.rejects(readEventStream(stalledFetch(['x']), '/x', {}, {
        idleMs: 1000, onText: () => assert.fail('nothing read'), check: () => { throw new Error('session'); },
    }), /session/);
});

// LF-1737 (27/11): «teste» was not picked up and the setup page said nothing for 15 s: the voice's
// error was never shown before the stage. The mic step now ends at once with that error.
test('the mic step says what the voice error was, or the old sentence when there is none', async () => {
    const { micFailNote } = await loadModule('Components/Mida/Event/eventChecklist.js');
    assert.match(micFailNote(null), /^Não ouvi nada/);
    assert.match(micFailNote(''), /^Não ouvi nada/);
    assert.equal(micFailNote('WebSocket error 1006'), 'O reconhecimento de voz falhou: WebSocket error 1006. Tente outra vez; se repetir, use o «Vídeo da Mida».');
    assert.ok(micFailNote('x'.repeat(500)).length < 300, 'capped');
    for (const busy of ['NotReadableError: Could not start audio source', 'Could not start audio source', 'Device in use']) {
        assert.match(micFailNote(busy), /^O microfone está ocupado .*Feche outras apps que usem o microfone/, busy);
    }
    const { readFileSync } = await import('node:fs');
    const page = readFileSync(new URL('../../resources/js/Pages/Mida/Evento.jsx', import.meta.url), 'utf8');
    assert.match(page, /if \(voice\.error && micTestFailRef\.current\) micTestFailRef\.current\(micFailNote\(voice\.error\)\);/);
    assert.match(page, /fail\(micFailNote\(voiceRef\.current\?\.error\)\);/);
});
