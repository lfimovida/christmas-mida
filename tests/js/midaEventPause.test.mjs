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

const hook = readFileSync(new URL('../../resources/js/Components/Mida/useMidaAzureVoice.js', import.meta.url), 'utf8');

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
    assert.equal(ck.isPauseKey(key('m', { repeat: true })), false, 'a held key does not toggle again');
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
    assert.match(page, /if \(!stageRef\.current \|\| pausedRef\.current\) return;\s*\/\/[^\n]*\n\s*if \(echo\(text, gameOpen\(\) \? 3 : 1\)\) return;\s*\/\/[^\n]*\n\s*\/\/[^\n]*\n\s*const mode = modeFromSpeech\(text, buttonsRef\.current\);\s*if \(switchModeRef\.current\?\.\(mode\)\) return;\s*const routed = routeTranscript\(text, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\);/, 'a phrase heard while paused is dropped, else routed by the wake word');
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
    // t70 Chrome 1440: an inline pill sat glued to the status line and hid its end: the button gets its own line.
    assert.match(page, /onClick=\{togglePause\}\s*className=\{`mt-4 flex w-fit items-center/);
    assert.match(page, /paused \? "Retomar escuta" : "Pausar escuta"/);
    assert.match(page, /if \(!isPauseKey\(event\)\) return;/);
    // André (Natal, 27/11 13Z): «Começar» opens the stage LISTENING (no click); «Sair» clears it.
    // André 27/11 (reload): a resumed stage keeps its game; a fresh one starts clean.
    assert.match(page, /setPaused\(false\);\s*\/\/[^\n]*\n\s*const resuming = Boolean\(conversationRef\.current\);\s*if \(!resuming\) setPlaying\(false\);\s*setStage\(true\);/, 'start opens listening');
    assert.doesNotMatch(page, /setPaused\(true\);\s*setPlaying\(false\);\s*setStage\(true\);/, 'never opens paused again');
    assert.match(page, /setPaused\(false\);\s*setPlaying\(false\);\s*setStage\(false\);/, 'stop clears the pause');
    // t75 LOW-2: dark text on the orange paused button (projector contrast).
    assert.match(page, /paused \? "bg-status-caution text-fg-primary"/);
});

// ---------------------------------------------------------------- wake word --

test('she answers when «Mida» is in the first 4 words; only a LEADING name is taken out', () => {
    assert.deepEqual(ck.wakeWord('Mida, qual é a pontuação?'), { addressed: true, text: 'qual é a pontuação?' });
    assert.deepEqual(ck.wakeWord('mi da, conta uma piada'), { addressed: true, text: 'conta uma piada' });
    // t70/t34: mid-sentence the phrase goes as heard (cutting the name out mangled it).
    assert.deepEqual(ck.wakeWord('Olá Mida como estás?'), { addressed: true, text: 'Olá Mida como estás?' });
    assert.deepEqual(ck.wakeWord('Ó Mida!'), { addressed: true, text: 'Ó Mida!' });
    assert.deepEqual(ck.wakeWord('olha Mida a casa está gira'), { addressed: true, text: 'olha Mida a casa está gira' });
    assert.deepEqual(ck.wakeWord('então e tu Mida o que achas'), { addressed: true, text: 'então e tu Mida o que achas' });
    assert.equal(ck.wakeWord('Mida.').addressed, true);
    assert.equal(ck.wakeWord('Mida.').text, 'Mida.', 'only the name: the phrase goes as heard');
});

test('every spelling in WAKE_WORDS wakes her, accents and case aside', () => {
    assert.deepEqual(ck.WAKE_WORDS, ['mida', 'mída', 'nida', 'midas', 'mi da']);
    for (const w of ['Mida', 'MIDA', 'Mída', 'mída', 'Nida', 'Midas', 'mi da', 'Mi da']) {
        const r = ck.wakeWord(`${w}, que horas são?`);
        assert.equal(r.addressed, true, w);
        assert.equal(r.text, 'que horas são?', w);
    }
});

test('room talk without her name, or with it too late, is ignored', () => {
    assert.equal(ck.wakeWord('passa-me o vinho se faz favor').addressed, false);
    assert.equal(ck.wakeWord('ontem falei com o Francisco sobre a Mida').addressed, false, 'name past word 4');
    assert.equal(ck.wakeWord('a medida certa').addressed, false, '«medida» is not «Mida»');
    assert.equal(ck.wakeWord('amida').addressed, false);
    assert.equal(ck.wakeWord('mi').addressed, false, '«mi» alone is not «mi da»');
    assert.equal(ck.wakeWord('a mira está torta').addressed, false, 't75/t34: «mira» is not her name');
    assert.equal(ck.wakeWord('').addressed, false);
    assert.equal(ck.WAKE_WORD_WINDOW, 4);
    assert.equal(ck.wakeWord('um dois três Mida quatro').addressed, true, 'word 4 counts');
    assert.equal(ck.wakeWord('um dois três quatro Mida').addressed, false, 'word 5 does not');
});

test('routeTranscript: wake word on stage, everything passes while a game is playing', () => {
    assert.deepEqual(ck.routeTranscript('passa o pão'), { action: 'ignore', text: 'passa o pão' });
    assert.deepEqual(ck.routeTranscript('Mida, passa o pão'), { action: 'send', text: 'passa o pão' });
    assert.deepEqual(ck.routeTranscript('a resposta é Lisboa', { playing: true }), { action: 'send', text: 'a resposta é Lisboa' });
    assert.deepEqual(ck.routeTranscript('Mida, Lisboa', { playing: true }), { action: 'send', text: 'Mida, Lisboa' }, 'in a game the phrase goes as said');
    assert.deepEqual(ck.routeTranscript('   '), { action: 'ignore', text: '' });
});

test('Evento.jsx: an ignored phrase lights a dot for 2 s and its words never reach the TV; «Parar o jogo» ends the game exception; the mic test passes through', () => {
    assert.match(page, /data-testid="event-ignored" aria-hidden="true"/);
    assert.match(page, /setIgnored\(true\);/);
    assert.match(page, /setTimeout\(\(\) => setIgnored\(false\), 2000\)/);
    assert.doesNotMatch(page, /setIgnored\(routed\.text\)|\{ignored\.|não era para mim/, 'no chatter text on screen');
    // The setup mic test is handled before any wake-word routing.
    assert.ok(page.indexOf('micTestRef.current(text);') < page.indexOf('routeTranscript(text'), 'mic test first');
    assert.equal((page.match(/if \(control\.key === "stop"\) setPlaying\(false\);/g) || []).length, 2, 'button and «b» key');
    assert.equal((page.match(/setPlaying\(false\);/g) || []).length, 6, 'start, stop, the two «Parar o jogo» paths, the closing line and «Recomeçar do zero»');
    // prod 27/11: and the closing line ends it too
    assert.match(page, /gameEnded\(answer, playingGame\.closing\)\) setPlaying\(false\)/);
});

// ------------------------------------------------------- barge-in (t75 MEDIUM) --

test('room talk does not cut her off; her name or a game answer does', () => {
    assert.equal(ck.mayBargeIn('passa-me o vinho'), false);
    assert.equal(ck.mayBargeIn('Mida, espera'), true);
    assert.equal(ck.mayBargeIn('olha Mída para'), true);
    assert.equal(ck.mayBargeIn('a mira está torta'), false);
    assert.equal(ck.mayBargeIn('Lisboa', { playing: true }), true);
});

test('the hook asks shouldBargeIn before cutting her off, and defaults to the old behaviour', () => {
    assert.match(hook, /shouldBargeIn, phrases(, nativeOnly = false)? \} = \{\}\) \{/);
    assert.match(hook, /if \(partial\.length >= 4 && \(shouldBargeInRef\.current\?\.\(partial\) \?\? true\)\) \{\s*cancelSpeech\(\);/);
    assert.match(page, /shouldBargeIn: \(partial\) => mayBargeIn\(partial, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\)/);
});

// André #43 (27/11): the rule on stage, and her name as an Azure phrase hint (t34).
test('«Diga “Mida, …”» shows only while she listens, not paused, not in a game; the recogniser expects her name', () => {
    assert.equal(ck.SAY_MIDA_HINT, 'Diga “Mida, …” para falar comigo');
    assert.equal(ck.showSayMida({ listening: true }), true);
    assert.equal(ck.showSayMida({ listening: true, paused: true }), false);
    assert.equal(ck.showSayMida({ listening: true, playing: true }), false);
    assert.equal(ck.showSayMida({ listening: false }), false);
    assert.match(page, /showSayMida\(\{ listening: voice\.listening, paused, playing, openMic \}\) && \(\s*<p data-testid="event-say-mida"[^>]*>\{SAY_MIDA_HINT\}<\/p>/);
    assert.ok(ck.STAGE_PHRASES.includes('Mida'));
    assert.match(page, /phrases: STAGE_PHRASES,/);
    assert.match(hook, /PhraseListGrammar\.fromRecognizer\(recognizer\);\s*for \(const p of phrasesRef\.current\) list\.addPhrase\(p\);/);
});
