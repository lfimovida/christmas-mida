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
