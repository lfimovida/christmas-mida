// LF-1919 option 1 — HYBRID voice: gpt-realtime listens and thinks in text, the
// chain's Azure pt-PT voice speaks it sentence by sentence.

import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    createRealtimeDispatcher,
    createHybridSpeech,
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
    assert.match(hook, /if \(session\.speech === "azure"\) session\.hybrid\.delta\(id, delta\)/);
    assert.match(hook, /if \(session\.speech === "azure"\) session\.hybrid\.done\(id\)/);
    assert.match(hook, /if \(session\.speech === "azure"\) session\.hybrid\.started\(id\)/, "each response is announced by its id");
    assert.match(hook, /session\.hybrid\?\.cancel\(\);\s*speakerRef\.current\?\.cancelSpeech\?\.\(\)/, "barge-in drops the response, then silences the voice");
    assert.match(hook, /if \(speakerRef\.current\?\.speakNext\?\.\(sentence\) === false\) return false;/, "a dropped sentence is not awaited");
    assert.match(hook, /!session\.hybrid\.awaiting\) finishSpeech\(session\)/);
});

test("the widget lends the Azure voice to the realtime hook only where Azure Speech exists, and forwards its idle", () => {
    const widget = read("resources/js/Components/Mida/MidaWidget.jsx");
    assert.match(widget, /speaker: speech \? azureVoice : null,/);
    assert.match(widget, /realtimeVoiceRef\.current\?\.speakerIdle\?\.\(\)/);
});

// ── Francisco's review 23/11 (#1587) ────────────────────────────────────────

function hybrid({ drop = () => false } = {}) {
    const said = [];
    const h = createHybridSpeech((sentence) => {
        if (drop(sentence)) return false;
        said.push(sentence);
        return true;
    });
    return { said, h };
}

test("barge-in: the cancelled response's late text is never spoken nor glued onto the next answer", () => {
    const { said, h } = hybrid();
    h.started("r1");
    h.delta("r1", "O processo da Ana está em simulação. A FINE do");
    assert.deepEqual(said, ["O processo da Ana está em simulação."]);
    h.cancel();                                   // the person talks over her
    assert.equal(h.delta("r1", " Santander chegou ontem. "), false, "late delta of r1 dropped");
    h.done("r1");                                 // late done of r1: nothing flushed
    assert.deepEqual(said, ["O processo da Ana está em simulação."]);
    h.started("r2");
    h.delta("r2", "Claro, diga.");
    h.done("r2");
    assert.deepEqual(said, ["O processo da Ana está em simulação.", "Claro, diga."], "r2 starts clean: no «A FINE do» in front");
});

test("text from a response that was never announced, or from an older one, is not spoken", () => {
    const { said, h } = hybrid();
    assert.equal(h.delta("rX", "Olá. "), false, "nothing before response.created");
    h.started("r1");
    h.delta("r1", "Primeira parte");
    h.started("r2");                              // a new response supersedes r1's half sentence
    assert.equal(h.delta("r1", " fim. "), false);
    h.delta("r2", "Segunda.");
    h.done("r2");
    assert.deepEqual(said, ["Segunda."]);
});

test("stuck mic: a sentence the voice drops is not awaited, so the turn can end", () => {
    const { said, h } = hybrid({ drop: (x) => /^\|[-| ]+\|$/.test(x) });
    h.started("r1");
    h.delta("r1", "|---|---|\n");
    h.done("r1");
    assert.deepEqual(said, []);
    assert.equal(h.awaiting, false, "nothing queued → nothing to wait for (speakerIdle would never come)");
    h.started("r2");
    h.delta("r2", "Tem dois processos.");
    h.done("r2");
    assert.equal(h.awaiting, true);
    h.idle();
    assert.equal(h.awaiting, false);
});

test("«Sr.», «Dra.», «n.º» and a list number do not end a sentence; a real end still does", () => {
    const { out, s } = stream();
    s.push("O Sr. Silva e a Dra. Ana assinaram o contrato n.º 12. ");
    assert.deepEqual(out, ["O Sr. Silva e a Dra. Ana assinaram o contrato n.º 12."]);
    s.push("Passos:\n1.");
    s.push(" Pedir");
    assert.deepEqual(out.slice(1), ["Passos:"], "«1.» at the start of a line is not a sentence of its own");
    s.push(" a FINE. ");
    assert.deepEqual(out.slice(2), ["1. Pedir a FINE."]);
    s.push("São 12.");
    s.push(" Depois");
    assert.deepEqual(out.slice(3), ["São 12."], "a number that ends a sentence mid-line still cuts");
});

