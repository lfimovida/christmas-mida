// LF-101111 — the spoken turns of a realtime voice session are saved in the
// Mida history in the order the chat shows them (createTurnSaver).

import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import {
    createTurnSaver,
    isPlaceholderTurn,
    userTurnMessage,
} from "../../resources/js/Components/Mida/realtimeVoice.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

function recorder() {
    const saved = [];
    const sessions = [];
    const saver = createTurnSaver(async (turn) => {
        saved.push(`${turn.role}:${turn.content}`);
        sessions.push(turn.session_id);
    });
    return { saved, saver, sessions };
}

const assistant = (id, content, done) => ({ id: `rt-${id}`, role: "assistant", content, done, sessionId: "s1" });
// A bubble of the person's, from the session "s1" (the hook adds the session id).
const said = (...args) => ({ ...userTurnMessage(...args), sessionId: "s1" });

test("a plain exchange is saved person first, then Mida, once each", async () => {
    const { saved, saver } = recorder();
    saver.track(said("u1", "committed", { transcription: true }));
    saver.track(said("u1", "completed", { text: "Quantos processos tenho?" }));
    saver.track(assistant("r1", "Tem", false));
    saver.track(assistant("r1", "Tem três", false));
    saver.track(assistant("r1", "Tem três processos.", true));
    // A late duplicate of the same bubble does not save it twice.
    saver.track(assistant("r1", "Tem três processos.", true));
    await saver.idle();
    assert.deepEqual(saved, ["user:Quantos processos tenho?", "assistant:Tem três processos."]);
});

test("her transcript arriving after Mida's answer still lands above it", async () => {
    const { saved, saver } = recorder();
    saver.track(said("u1", "committed", { transcription: true }));
    saver.track(assistant("r1", "Tem três processos.", true));
    await saver.idle();
    assert.deepEqual(saved, [], "the reply waits for the question above it");
    saver.track(said("u1", "completed", { text: "Quantos processos tenho?" }));
    await saver.idle();
    assert.deepEqual(saved, ["user:Quantos processos tenho?", "assistant:Tem três processos."]);
});

test("bubbles without words are never saved, and do not block the next ones", async () => {
    const { saved, saver } = recorder();
    saver.track(said("u1", "committed", { transcription: true }));
    saver.track(said("u1", "failed"));
    saver.track(assistant("r1", "Pode repetir?", true));
    saver.track(said("u2", "committed", { transcription: false }));
    saver.track(assistant("r2", "Claro.", true));
    await saver.idle();
    assert.deepEqual(saved, ["assistant:Pode repetir?", "assistant:Claro."]);
    assert.equal(isPlaceholderTurn(userTurnMessage("x", "committed", { transcription: true })), true);
    assert.equal(isPlaceholderTurn({ role: "user", content: "olá" }), false);
});

test("a reply cut off by her next turn is saved as far as it got", async () => {
    const { saved, saver } = recorder();
    saver.track(said("u1", "completed", { text: "Fala-me do processo 5011" }));
    saver.track(assistant("r1", "O processo 5011 está", false));
    saver.track(said("u2", "committed", { transcription: true }));
    saver.track(said("u2", "completed", { text: "Espera, o 5012" }));
    await saver.idle();
    assert.deepEqual(saved, [
        "user:Fala-me do processo 5011",
        "assistant:O processo 5011 está",
        "user:Espera, o 5012",
    ]);
});

test("close() saves what is done and drops a bubble still waiting", async () => {
    const { saved, saver } = recorder();
    saver.track(said("u1", "committed", { transcription: true }));
    saver.track(assistant("r1", "Olá.", true));
    saver.close();
    await saver.idle();
    assert.deepEqual(saved, ["assistant:Olá."]);
    // A late transcript of the dropped bubble would land below Mida's answer: ignored.
    saver.track(said("u1", "completed", { text: "olá" }));
    saver.track({ id: "rt-u-9", role: "user", content: "nova pergunta", done: true, sessionId: "s1" });
    await saver.idle();
    assert.deepEqual(saved, ["assistant:Olá.", "user:nova pergunta"]);
});

test("one failed save does not stop the next ones, and saves run in order", async () => {
    const calls = [];
    let release;
    const gate = new Promise((r) => { release = r; });
    const saver = createTurnSaver(async (turn) => {
        calls.push(turn.content);
        if (turn.content === "um") await gate;
        if (turn.content === "dois") throw new Error("rede");
    });
    saver.track({ id: "rt-u-1", role: "user", content: "um", done: true, sessionId: "s1" });
    saver.track({ id: "rt-2", role: "assistant", content: "dois", done: true, sessionId: "s1" });
    saver.track({ id: "rt-u-3", role: "user", content: "três", done: true, sessionId: "s1" });
    await new Promise((r) => setTimeout(r, 5));
    assert.deepEqual(calls, ["um"], "the second waits for the first");
    release();
    await saver.idle();
    assert.deepEqual(calls, ["um", "dois", "três"]);
});

test("each turn carries the session it was spoken in, and a bubble without one is never saved", async () => {
    const { saved, saver, sessions } = recorder();
    saver.track({ id: "rt-u-a", role: "user", content: "sessão um", done: true, sessionId: "s1" });
    saver.track({ id: "rt-u-b", role: "user", content: "sem sessão", done: true });
    saver.track({ id: "rt-u-c", role: "user", content: "sessão dois", done: true, sessionId: "s2" });
    await saver.idle();
    assert.deepEqual(saved, ["user:sessão um", "user:sessão dois"]);
    assert.deepEqual(sessions, ["s1", "s2"]);
});

test("the hook stamps every bubble and every tool call with the server's session id", () => {
    const hook = readFileSync(join(root, "resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
    assert.match(hook, /session_id: session\.id \}/, "tool calls");
    assert.equal((hook.match(/sessionId: session\.id/g) || []).length, 6, "two assistant + three user bubbles + the Azure Speech transcript (LF-1919 FAIL 1)");
});

test("the widget feeds every realtime bubble to the saver and posts to the owned endpoint", () => {
    const widget = readFileSync(join(root, "resources/js/Components/Mida/MidaWidget.jsx"), "utf8");
    assert.match(widget, /turnSaverRef\.current\?\.track\(message\)/);
    assert.match(widget, /\/web-api\/mida\/conversations\/\$\{id\}\/realtime-turns/);
    assert.match(widget, /turnSaverRef\.current = newTurnSaver\(userId\)/, "a change of identity gets a fresh saver");
});
