// LF-1919 option 1 — HYBRID voice: gpt-realtime listens and thinks in text, the
// chain's Azure pt-PT voice speaks it sentence by sentence.

import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    createRealtimeDispatcher,
    createSentenceStream,
    hybridBargeInEvents,
} from "../../resources/js/Components/Mida/realtimeVoice.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => readFileSync(join(root, p), "utf8");

function stream() {
    const out = [];
    return { out, s: createSentenceStream((x) => out.push(x)) };
}

test("the first sentence is spoken as soon as it is complete, before the rest arrives", () => {
    const { out, s } = stream();
    s.push("Tem três processos");
    assert.deepEqual(out, []);
    s.push(" em curso.");
    assert.deepEqual(out, [], "a terminator needs the following space to count");
    s.push(" O mais");
    assert.deepEqual(out, ["Tem três processos em curso."]);
    s.push(" antigo é o 5011.");
    s.end();
    assert.deepEqual(out, ["Tem três processos em curso.", "O mais antigo é o 5011."]);
});

test("numbers, hours and amounts are never cut in the middle", () => {
    const { out, s } = stream();
    for (const d of ["Pede 1.", "500 € às 14:", "30, taxa 3,", "5%. Fica", " bem?"]) s.push(d);
    s.end();
    assert.deepEqual(out, ["Pede 1.500 € às 14:30, taxa 3,5%.", "Fica bem?"]);
});

test("several sentences in one delta go out together, and empty pieces never", () => {
    const { out, s } = stream();
    s.push("Sim. Não! Talvez? ");
    s.end();
    s.end();
    assert.deepEqual(out, ["Sim. Não! Talvez?"]);
});

test("reset drops the half sentence of a reply she was interrupted in", () => {
    const { out, s } = stream();
    s.push("O processo está em");
    s.reset();
    s.push("Diga.");
    s.end();
    assert.deepEqual(out, ["Diga."]);
});

test("text-only events reach the same handlers as the audio transcript", () => {
    const seen = [];
    const dispatch = createRealtimeDispatcher({
        onAssistantDelta: (id, d) => seen.push(["delta", id, d]),
        onAssistantDone: (id, t) => seen.push(["done", id, t]),
    });
    dispatch({ type: "response.output_text.delta", response_id: "r1", delta: "Olá" });
    dispatch({ type: "response.output_text.done", response_id: "r1", text: "Olá." });
    assert.deepEqual(seen, [["delta", "r1", "Olá"], ["done", "r1", "Olá."]]);
});

test("barge-in with the Azure voice cancels the generation only, never a WebRTC buffer", () => {
    assert.deepEqual(hybridBargeInEvents({ responseActive: true }), [{ type: "response.cancel" }]);
    assert.deepEqual(hybridBargeInEvents({ responseActive: false }), []);
});

test("the hook hands sentences to the speaker, and stops it on barge-in and close", () => {
    const hook = read("resources/js/Components/Mida/useMidaRealtimeVoice.js");
    assert.match(hook, /speakerRef\.current\?\.speakNext\?\.\(sentence\)/);
    assert.match(hook, /session\.speech = data\.speech === "azure" && speakerRef\.current\?\.speakNext \? "azure" : "realtime"/,
        "azure only when the server says so AND a speaker exists");
    assert.ok((hook.match(/speakerRef\.current\?\.cancelSpeech\?\.\(\)/g) || []).length >= 2, "barge-in and close both silence it");
    assert.match(hook, /if \(session\.speech === "azure"\) session\.stream\.push\(delta\)/);
    assert.match(hook, /if \(session\.speech === "azure"\) session\.stream\.end\(\)/);
});

test("the widget lends the Azure voice to the realtime hook only where Azure Speech exists, and forwards its idle", () => {
    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.match(widget, /speaker: speech \? azureVoice : null,/);
    assert.match(widget, /realtimeVoiceRef\.current\?\.speakerIdle\?\.\(\)/);
});
