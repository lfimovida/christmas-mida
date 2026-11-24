// LF-101160 (LF-1919, Francisco's DEV check of #1667): the person's words were
// transcribed badly («Quantas notificações tenho por ler?» → «Notas notificações
// têm que perder.») because the Speech recogniser connected after they had started
// talking, and a second tap minted a second session (a 503 4 s after a good one).
// The hooks need a browser; their wiring is read in the source, as in the other
// realtime tests.
//
//   node --test tests/js/midaRealtimeStart.test.mjs
import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

import { TRANSCRIBER_READY_MAX_MS } from "../../resources/js/Components/Mida/realtimeVoice.js";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const realtime = readFileSync(join(root, "resources/js/Components/Mida/useMidaRealtimeVoice.js"), "utf8");
const azure = readFileSync(join(root, "resources/js/Components/Mida/useMidaAzureVoice.js"), "utf8");

const body = (src, name) => {
    const start = src.indexOf(`const ${name} = useCallback(`);
    assert.ok(start >= 0, `${name} exists`);
    const end = src.indexOf("\n    }, [", start);
    return src.slice(start, end);
};

test("a start in flight blocks a second one (no second session minted)", () => {
    const start = body(realtime, "startListening");
    assert.match(start, /if \(sessionRef\.current \|\| startingRef\.current\) return;/);
    assert.ok(start.indexOf("startingRef.current = token") < start.indexOf("await startSession()"), "flag set before the session starts");
    // t43 LOW-1 on #1684: only this start's token is cleared, never a newer start's.
    assert.match(start, /finally \{\s*if \(startingRef\.current === token\) startingRef\.current = false;/, "cleared however the start ends, only its own");
    assert.match(body(realtime, "stopListening"), /startingRef\.current = null;/, "an explicit stop lets the next tap start again");
});

test("the Speech token and SDK warm up before the session is minted", () => {
    const session = body(realtime, "startSession");
    const prewarm = session.indexOf("speakerRef.current?.prewarm?.()");
    assert.ok(prewarm >= 0 && prewarm < session.indexOf("apiUrl(SESSION_URL)"), "prewarm before the session POST");
});

test("the voice connects only once the recogniser listens, bounded by TRANSCRIBER_READY_MAX_MS", () => {
    const session = body(realtime, "startSession");
    const wait = session.indexOf("await Promise.race([transcriberReady");
    assert.ok(wait >= 0, "waits for the transcriber");
    assert.ok(wait > session.indexOf("speakerRef.current.transcribe(mic"), "after starting it");
    assert.ok(wait < session.indexOf("new RTCPeerConnection()"), "before WebRTC connects");
    assert.match(session.slice(wait, wait + 200), /TRANSCRIBER_READY_MAX_MS/);
    assert.equal(TRANSCRIBER_READY_MAX_MS, 2500);
});

test("transcribe() resolves when the recogniser really started, also on a failed start", () => {
    const transcribe = body(azure, "transcribe");
    assert.match(transcribe, /await new Promise\(\(resolve\) => \{\s*recognizer\.startContinuousRecognitionAsync\(resolve, \(err\) => \{\s*fail\("speech_start_failed", err\);\s*resolve\(\);/);
    assert.ok(transcribe.indexOf("await new Promise") < transcribe.lastIndexOf("return stop;"));
});

test("t43 LOW-2: the recogniser's stop reaches the session before its start is awaited", () => {
    const transcribe = body(azure, "transcribe");
    const handover = transcribe.indexOf("onStop?.(stop);");
    assert.ok(handover >= 0, "transcribe hands over its stop");
    assert.ok(handover < transcribe.indexOf("await new Promise"), "before waiting for the start (a stalled start can still be stopped)");
    const session = body(realtime, "startSession");
    assert.match(session, /onStop: keepStop/);
    assert.match(session, /const keepStop = \(stop\) => \{\s*if \(sessionRef\.current === session\) session\.stopTranscriber = stop;\s*else stop\(\);/);
});
