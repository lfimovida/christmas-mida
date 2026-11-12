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
