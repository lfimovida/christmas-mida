// André 27/11 14:4xZ (prod: «she is very unresponsive»): «Responder sem dizer Mida», default ON;
// guests can interrupt her; her own echo never counts; countdown keeps the «Mida, …» rule.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { openMicActive, routeTranscript, mayBargeIn, isOwnEcho, showSayMida, openMicFromStorage, saveOpenMic, OPEN_MIC_STORAGE_KEY } from "../../resources/js/Components/Mida/Event/eventChecklist.js";

const store = (init = {}) => {
    const m = new Map(Object.entries(init));
    return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)) };
};

test("open mic: a phrase without «Mida» is answered; OFF brings the wake word back", () => {
    assert.deepEqual(routeTranscript("qual é o prato principal", { openMic: true }), { action: "send", text: "qual é o prato principal" });
    assert.equal(routeTranscript("qual é o prato principal", { openMic: false }).action, "ignore");
    assert.deepEqual(routeTranscript("Mida, qual é o prato", { openMic: false }), { action: "send", text: "qual é o prato" });
    assert.deepEqual(routeTranscript("Mida, qual é o prato", { openMic: true }), { action: "send", text: "qual é o prato" }, "a leading name still goes");
    assert.equal(routeTranscript("   ", { openMic: true }).action, "ignore");
});

test("open mic: a game countdown keeps the «Mida, …» rule (team prep talk is not answered)", () => {
    assert.equal(routeTranscript("vamos vender a caneta", { openMic: true, timerRunning: true }).action, "ignore");
    assert.equal(routeTranscript("Mida, quanto tempo falta", { openMic: true, timerRunning: true }).action, "send");
    assert.equal(mayBargeIn("vamos vender a caneta", { openMic: true, timerRunning: true }), false);
});

test("barge-in: with open mic any real guest phrase interrupts; noise and one word do not", () => {
    assert.equal(mayBargeIn("espera aí Mida não", { openMic: false }), true, "name anywhere early");
    assert.equal(mayBargeIn("espera aí que eu", { openMic: false }), false, "OFF: only her name");
    assert.equal(mayBargeIn("espera aí que eu", { openMic: true }), true);
    assert.equal(mayBargeIn("hã", { openMic: true }), false);
    assert.equal(mayBargeIn("olá", { openMic: true }), false, "one word is not enough");
});

test("her own voice never interrupts her nor is answered (echo guard at the call site)", () => {
    const spoken = "Boa noite a todos, bem-vindos ao jantar de Natal da Liberdade Financeira";
    const partial = "bem-vindos ao jantar de Natal";
    // What Evento.jsx does: mayBargeIn(...) && !echo(partial)
    assert.equal(mayBargeIn(partial, { openMic: true }) && !isOwnEcho(partial, spoken, { speaking: true }), false);
    const guest = "quero perguntar uma coisa";
    assert.equal(mayBargeIn(guest, { openMic: true }) && !isOwnEcho(guest, spoken, { speaking: true }), true);
});

test("the toggle: default ON, persisted, survives a broken storage", () => {
    assert.equal(openMicFromStorage(store()), true, "default ON");
    assert.equal(openMicFromStorage(store({ [OPEN_MIC_STORAGE_KEY]: "0" })), false);
    const s = store();
    saveOpenMic(s, false);
    assert.equal(openMicFromStorage(s), false);
    saveOpenMic(s, true);
    assert.equal(openMicFromStorage(s), true);
    const broken = { getItem: () => { throw new Error("blocked"); }, setItem: () => { throw new Error("blocked"); } };
    assert.equal(openMicFromStorage(broken), true);
    assert.doesNotThrow(() => saveOpenMic(broken, false));
    assert.equal(showSayMida({ listening: true, openMic: true }), false, "no «Diga Mida» hint while she answers without it");
    assert.equal(showSayMida({ listening: true, openMic: false }), true);
});

test("t73: a game that takes only «Mida, …» (Vendam-me isto!) keeps the rule even with the toggle ON", () => {
    assert.equal(openMicActive({ openMic: true, playing: true, bareAnswers: false }), false);
    assert.equal(openMicActive({ openMic: true, playing: true, bareAnswers: true }), true, "quiz answers stay open");
    assert.equal(openMicActive({ openMic: true, playing: false, bareAnswers: false }), true, "game over = open again");
    assert.equal(openMicActive({ openMic: false, playing: false }), false);
    const open = openMicActive({ openMic: true, playing: true, bareAnswers: false });
    assert.equal(routeTranscript("este produto é o melhor do mundo", { openMic: open }).action, "ignore", "an ad line is not answered");
    assert.equal(mayBargeIn("este produto é o melhor", { openMic: open }), false);
});

test("Evento.jsx wires the toggle into routing, barge-in and the hint", () => {
    const src = readFileSync(new URL("../../resources/js/Pages/Mida/Evento.jsx", import.meta.url), "utf8");
    assert.match(src, /data-testid="event-open-mic"/);
    assert.match(src, /role="switch"[\s\S]{0,120}aria-checked=\{openMic\}/);
    assert.match(src, /mayBargeIn\(partial, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\) && !echo\(partial\)/);
    assert.match(src, /routeTranscript\(text, \{ playing: gameOpen\(\), \.\.\.micRule\(\) \}\)/);
    assert.match(src, /if \(echo\(text, gameOpen\(\) \? 3 : 1\)\) return;[\s\S]{0,400}routeTranscript/, "the echo check runs before routing");
    assert.match(src, /timerRunning: timerEndRef\.current !== null/);
    assert.match(src, /openMic: openMicActive\(\{ openMic: openMicRef\.current, playing: playingRef\.current, bareAnswers: playingGameRef\.current\?\.bareAnswers \}\)/);
    assert.match(src, /showSayMida\(\{ listening: voice\.listening, paused, playing, openMic \}\)/);
});
