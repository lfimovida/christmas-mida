// LF-1737 (Natal, André): no palco a Mida estava sempre a ouvir e respondia às
// conversas da sala. «Pausar escuta» (botão ou tecla «m») fecha o microfone e
// nada o volta a abrir (mãos-livres, o vigia de 4 s, o fim da fala dela) até
// «Retomar escuta». Ela acaba o que está a dizer; os botões dos jogos funcionam.
//
//   node --test tests/js/midaEventPause.test.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { loadModule } from './renderPage.mjs';

const ck = await loadModule('Components/Mida/Event/eventChecklist.js');
const page = readFileSync(new URL('../../resources/js/Pages/Mida/Evento.jsx', import.meta.url), 'utf8');

const key = (k, extra = {}) => ({ key: k, target: { tagName: 'BODY' }, ...extra });

test('«m» toggles the pause, in either case, never while typing or with a modifier', () => {
    assert.equal(ck.PAUSE_HOTKEY, 'm');
    assert.equal(ck.isPauseKey(key('m')), true);
    assert.equal(ck.isPauseKey(key('M')), true);
    assert.equal(ck.isPauseKey(key('m', { target: { tagName: 'INPUT' } })), false);
    assert.equal(ck.isPauseKey(key('m', { target: { tagName: 'TEXTAREA' } })), false);
    assert.equal(ck.isPauseKey(key('m', { target: { tagName: 'DIV', isContentEditable: true } })), false);
    for (const mod of ['ctrlKey', 'metaKey', 'altKey']) {
        assert.equal(ck.isPauseKey(key('m', { [mod]: true })), false, mod);
    }
    assert.equal(ck.isPauseKey(key('n')), false);
});

test('the pause key is not a game key, and no game key pauses', () => {
    for (const c of ck.GAME_CONTROLS) {
        assert.notEqual(c.hotkey.toLowerCase(), ck.PAUSE_HOTKEY, c.key);
        assert.equal(ck.isPauseKey(key(c.hotkey)), false, c.key);
    }
    assert.equal(ck.controlForKey(key('m')), null);
});

test('paused, the 4 s watchdog never reopens the microphone', () => {
    const base = { stage: true, eventVoice: true, listening: false, speaking: false, loading: false };
    assert.equal(ck.shouldReopenMic(base), true);
    assert.equal(ck.shouldReopenMic({ ...base, paused: false }), true);
    assert.equal(ck.shouldReopenMic({ ...base, paused: true }), false);
});

test('hands-free (the hook\'s own restart after a session ends) is off while paused', () => {
    assert.equal(ck.handsFree({ stage: true, paused: false }), true);
    assert.equal(ck.handsFree({ stage: true }), true);
    assert.equal(ck.handsFree({ stage: true, paused: true }), false);
    assert.equal(ck.handsFree({ stage: false, paused: false }), false);
});

test('the room sees the pause', () => {
    assert.equal(ck.micStatusLabel({ paused: true }), 'Em pausa · não estou a ouvir');
    assert.equal(ck.micStatusLabel({ paused: true, listening: true }), 'Em pausa · não estou a ouvir');
    assert.equal(ck.micStatusLabel({ paused: true, speaking: true }), 'A falar · escuta em pausa');
    assert.equal(ck.micStatusLabel({ paused: true, loading: true }), 'A pensar…');
    assert.equal(ck.micStatusLabel({ listening: true }), 'A ouvir');
    assert.equal(ck.micStatusLabel({}), 'Microfone desligado');
    assert.equal(ck.micStatusLabel({ speaking: true }), 'A falar');
});

// The page wires the helpers into EVERY path that (re)opens the microphone or answers a phrase.
// (The page itself needs the Azure hook and Inertia; these pin the wiring in its source.)
test('Evento.jsx: every path that reopens the microphone or sends a phrase honours the pause', () => {
    assert.match(page, /continuous:\s*handsFree\(\{\s*stage,\s*paused\s*\}\)/, 'hook hands-free follows the pause');
    assert.match(page, /if \(stageRef\.current && !pausedRef\.current\) sendRef\.current\?\.\(text\)/, 'a phrase heard while paused is dropped');
    assert.match(page, /if \(stageRef\.current && !pausedRef\.current && !voiceRef\.current\?\.listening\) voiceRef\.current\?\.startListening/, 'end of her speech does not reopen');
    assert.match(page, /shouldReopenMic\(\{[^}]*paused: pausedRef\.current/, 'watchdog gets the pause');
    assert.match(page, /if \(paused\) voiceRef\.current\?\.stopListening\?\.\(\);\s*else if \(!voice\.listening && !voice\.speaking\) voiceRef\.current\?\.startListening/, 'hands-free effect: pause closes, resume reopens');
    assert.match(page, /\}, \[stage, eventVoice, paused\]\);/, 'the hands-free effect re-runs on the pause');
    assert.match(page, /eventVoice && !paused && !voice\.listening && !voice\.speaking && \(/, '«Ligar» is hidden while paused');
    // Every startListening call on the stage is one of the guarded ones above (+ the mic test of the setup list).
    const starts = page.match(/startListening\?\.\(\)/g) || [];
    assert.equal(starts.length, 5, `startListening calls: ${starts.length}`);
});

test('Evento.jsx: a visible button and the «m» key, reset by «Começar» and «Sair»', () => {
    assert.match(page, /data-testid="event-pause"/);
    assert.match(page, /aria-pressed=\{paused\}/);
    assert.match(page, /paused \? "Retomar escuta" : "Pausar escuta"/);
    assert.match(page, /if \(!isPauseKey\(event\)\) return;/);
    assert.equal((page.match(/setPaused\(false\);/g) || []).length, 2, 'start and stop both clear the pause');
});
