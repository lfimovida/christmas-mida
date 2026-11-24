// LF-1919 — the pure half of Mida's gpt-realtime voice (useMidaRealtimeVoice.js).
//
// Everything here is plain data in, plain data out, so it can be tested with
// `node --test` without a browser, a microphone or Azure: which realtime event
// means what, when a tool turn may continue, what barge-in sends, and how the
// loudness of her voice becomes a mouth shape for the avatar.

/** The data channel the realtime API listens on (Azure and OpenAI GA). */
export const DATA_CHANNEL = "oai-events";

/** LF-1919 — what the person sees for a realtime service error (its raw text stays in the console). */
export const REALTIME_ERROR_MESSAGE = "A voz em tempo real teve um problema. Tente de novo.";

/** Our own endpoints: the ephemeral session and the server-side tool runner. */
// LF-101160: longest wait for the Speech recogniser to be listening before the realtime voice connects.
export const TRANSCRIBER_READY_MAX_MS = 2500;
export const SESSION_URL = "/web-api/mida/realtime/session";
export const TOOL_URL = "/web-api/mida/realtime/tool";
/** Usage of each response.done (recorded server-side as client-reported). */
export const USAGE_URL = "/web-api/mida/realtime/usage";
/** «WebRTC never came up» — counts toward the server's circuit breaker. */
export const REPORT_URL = "/web-api/mida/realtime/report";

/**
 * The body POSTed to USAGE_URL for one `response.done`, or null when it carries
 * no usage. Only the token-detail objects travel (the server clamps them again).
 */
export function usagePayload(usage) {
    if (!usage || typeof usage !== "object") return null;
    const pick = (o) => (o && typeof o === "object" ? o : undefined);
    const input = pick(usage.input_token_details);
    const output = pick(usage.output_token_details);
    if (!input && !output) return null;
    return { usage: { input_token_details: input ?? {}, output_token_details: output ?? {} } };
}

/**
 * The body POSTed to USAGE_URL for one finished transcription of what the person
 * said (`conversation.item.input_audio_transcription.completed`), or null. The
 * transcription model bills its own tokens apart from the response (Francisco's
 * review 23/11: they were never counted). Token usage only: a `duration` usage
 * (whisper-style, billed per second) carries no tokens to record.
 */
export function transcriptionUsagePayload(usage) {
    if (!usage || typeof usage !== "object" || usage.type === "duration") return null;
    const details = usage.input_token_details && typeof usage.input_token_details === "object" ? usage.input_token_details : null;
    const input = details
        ? { text_tokens: details.text_tokens ?? 0, audio_tokens: details.audio_tokens ?? 0 }
        : { audio_tokens: usage.input_tokens ?? 0 };
    const output = { text_tokens: usage.output_tokens ?? 0 };
    if (!details && usage.input_tokens == null && usage.output_tokens == null) return null;
    return { kind: "transcription", usage: { input_token_details: input, output_token_details: output } };
}

/**
 * The one wait that cannot come from the server: the session request itself
 * (every other timeout arrives IN its response, from MIDA_REALTIME_*).
 */
export const SESSION_REQUEST_TIMEOUT_MS = 15000;

// ── Lip-sync from amplitude ─────────────────────────────────────────────────
// gpt-realtime sends no visemes. The avatar's mouth is driven by Azure viseme
// ids (MidaModel.applyViseme: 0 = silence, anything else opens a morph), so the
// level of the remote audio is mapped onto a few of those ids, from closed to
// wide open: 0 silence, 21 lips nearly closed (p/b/m), 4 (ɛ) half open,
// 1 (ə/ʌ) open, 2 (ɑ) wide open. The thresholds come from the session response
// (MIDA_REALTIME_LIPSYNC_*); these are only the defaults the server also uses.
export const DEFAULT_LIPSYNC = Object.freeze({ silence: 0.015, low: 0.04, mid: 0.08, high: 0.14 });

/** The server's thresholds when they are four ascending numbers, else the defaults. */
export function lipsyncThresholds(value) {
    const keys = ["silence", "low", "mid", "high"];
    const nums = keys.map((k) => Number(value?.[k]));
    const ok = nums.every((n) => Number.isFinite(n) && n >= 0) && nums.every((n, i) => i === 0 || n > nums[i - 1]);
    return ok ? Object.freeze(Object.fromEntries(keys.map((k, i) => [k, nums[i]]))) : DEFAULT_LIPSYNC;
}

/** RMS of an AnalyserNode time-domain frame (bytes centred on 128), 0..1. */
export function rmsFromTimeDomain(frame) {
    if (!frame || frame.length === 0) return 0;
    let sum = 0;
    for (let i = 0; i < frame.length; i += 1) {
        const v = (frame[i] - 128) / 128;
        sum += v * v;
    }
    return Math.sqrt(sum / frame.length);
}

/** Loudness (RMS, 0..1) → an Azure viseme id the avatar already understands. */
export function amplitudeToViseme(level, thresholds = DEFAULT_LIPSYNC) {
    const t = thresholds || DEFAULT_LIPSYNC;
    const n = Number(level);
    if (!Number.isFinite(n) || n < t.silence) return 0;
    if (n < t.low) return 21;
    if (n < t.mid) return 4;
    if (n < t.high) return 1;
    return 2;
}

// ── Events sent on the data channel ─────────────────────────────────────────

/** The tool's result back to the model (the server already ran it). */
export function functionCallOutputEvent(callId, output) {
    return {
        type: "conversation.item.create",
        item: { type: "function_call_output", call_id: String(callId), output: String(output ?? "") },
    };
}

export const RESPONSE_CREATE = Object.freeze({ type: "response.create" });

/**
 * MIDA_REALTIME_TURN_DETECTION=none: no voice-activity detection, so the person
 * ends the turn with the mic button — the audio so far is committed and an
 * answer requested.
 */
export const MANUAL_TURN_EVENTS = Object.freeze([
    Object.freeze({ type: "input_audio_buffer.commit" }),
    RESPONSE_CREATE,
]);

// ── Fallback (MIDA_REALTIME_FALLBACK) ───────────────────────────────────────
// When the session cannot be minted (the server says which fallback applies in
// its 503) or WebRTC never connects (the fallback came with the session), the
// widget falls back to today's speech chain — never when it is `none`.

/** @param {{ fallback?: string }|null|undefined} body the session response, or the 503 body */
export function wantsSpeechFallback(body) {
    return String(body?.fallback ?? "").toLowerCase() === "speech";
}

/** A positive number of milliseconds from the session response, else the default. */
export function timeoutMs(value, fallbackMs) {
    const n = Number(value);
    return Number.isFinite(n) && n > 0 ? n : fallbackMs;
}

/**
 * Barge-in: the person started talking over her. Stop what she is saying —
 * `response.cancel` stops generation (only when a response is still running,
 * otherwise Azure answers with an error event) and `output_audio_buffer.clear`
 * drops the audio already queued for WebRTC playback.
 */
export function bargeInEvents({ responseActive, speaking }) {
    const events = [];
    if (responseActive) events.push({ type: "response.cancel" });
    if (speaking || responseActive) events.push({ type: "output_audio_buffer.clear" });
    return events;
}

// ── The tool turn ───────────────────────────────────────────────────────────
// A response can ask for several function calls. The model must only be asked
// to continue (response.create) once EVERY call of that response has its output
// and the response itself is done — one response.create per call would start
// overlapping responses.

export function createToolTurn(send) {
    let pending = 0;
    let outputs = 0;
    let responseActive = false;

    const maybeContinue = () => {
        if (pending === 0 && !responseActive && outputs > 0) {
            outputs = 0;
            send(RESPONSE_CREATE);
        }
    };

    return {
        responseStarted() {
            responseActive = true;
        },
        responseDone() {
            responseActive = false;
            maybeContinue();
        },
        callStarted() {
            pending += 1;
        },
        callFinished(callId, output) {
            pending = Math.max(0, pending - 1);
            send(functionCallOutputEvent(callId, output));
            outputs += 1;
            maybeContinue();
        },
        get responseActive() {
            return responseActive;
        },
        get pending() {
            return pending;
        },
        reset() {
            pending = 0;
            outputs = 0;
            responseActive = false;
        },
    };
}

// ── The person's side of the chat ───────────────────────────────────────────
// What the person says is transcribed by Azure AFTER her answer has often begun,
// so a bubble created only on the transcript lands below her reply. The bubble
// is opened when the audio is committed (before the response) and filled in
// when the transcript arrives. With transcription off it says so instead of
// waiting forever (LF-1919, André on DEV 20/11).

export const USER_PENDING_TEXT = "…";
export const USER_UNTRANSCRIBED_TEXT = "(mensagem de voz)";
export const USER_FAILED_TEXT = "(não foi possível transcrever)";

/**
 * The chat message for one spoken turn of the person.
 * @param {string} itemId the realtime conversation item
 * @param {"committed"|"completed"|"failed"} stage
 * @param {{ text?: string, transcription?: boolean }} [opts]
 */
export function userTurnMessage(itemId, stage, { text = "", transcription = true } = {}) {
    const id = `rt-u-${itemId}`;
    if (stage === "committed") {
        return { id, role: "user", content: transcription ? USER_PENDING_TEXT : USER_UNTRANSCRIBED_TEXT, done: !transcription };
    }
    const clean = String(text ?? "").trim();
    if (stage === "completed" && clean) return { id, role: "user", content: clean, done: true };
    return { id, role: "user", content: USER_FAILED_TEXT, done: true };
}

// ── The person's words through Azure Speech (LF-1919 FAIL 1) ────────────────
// MIDA_USER_TRANSCRIPTION=speech: the realtime resource transcribes nothing; the
// chain's Azure Speech recogniser (pt-PT) listens to the same microphone in the
// browser. Two listeners cut the audio into turns on their own, so each phrase
// Azure Speech finishes is matched to a realtime turn here:
//  - it fills the oldest turn still waiting for words;
//  - with none waiting, it is the rest of the last turn while the person has not
//    started a new one (Azure split one turn into two phrases);
//  - otherwise it arrived before its turn was committed, and waits for that commit.
// A turn that gets no words within USER_SPEECH_GRACE_MS of its commit says so,
// instead of «…» forever (and stops holding up the saved history behind it).

export const USER_SPEECH_GRACE_MS = 6000;

/**
 * @param {(itemId: string, stage: "completed"|"failed", text?: string) => void} emit
 * @param {{ graceMs?: number, setTimer?: Function, clearTimer?: Function }} [opts]
 */
export function createSpeechTranscriptMatcher(emit, { graceMs = USER_SPEECH_GRACE_MS, setTimer = setTimeout, clearTimer = clearTimeout } = {}) {
    let turns = [];          // committed turns, oldest first: { id, text, timer }
    let early = [];          // phrases heard before their turn was committed
    let lastOpen = false;    // the last turn may still grow (no new speech since its commit)
    const fill = (turn, text) => {
        turn.text = turn.text ? `${turn.text} ${text}` : text;
        if (turn.timer !== null) clearTimer(turn.timer);
        turn.timer = null;
        emit(turn.id, "completed", turn.text);
    };
    return {
        committed(itemId) {
            const turn = { id: String(itemId), text: "", timer: null };
            turns.push(turn);
            if (turns.length > 20) turns = turns.slice(-20);
            lastOpen = true;
            if (early.length) {
                const text = early.join(" ");
                early = [];
                fill(turn, text);
                return;
            }
            turn.timer = setTimer(() => {
                turn.timer = null;
                if (turn.text) return;
                // A phrase that still comes for it must not land on the turn before.
                if (turns[turns.length - 1] === turn) lastOpen = false;
                turns = turns.filter((t) => t !== turn);
                emit(turn.id, "failed");
            }, graceMs);
        },
        phrase(text) {
            const clean = String(text ?? "").trim();
            if (!clean) return;
            const waiting = turns.find((t) => !t.text);
            if (waiting) return fill(waiting, clean);
            const last = turns[turns.length - 1];
            if (last && lastOpen) return fill(last, clean);
            early.push(clean);
        },
        /** The person started a new turn: earlier leftovers belong to no turn any more. */
        speechStarted() {
            lastOpen = false;
            early = [];
        },
        /** The recogniser died: every turn still waiting says it could not be transcribed. */
        fail() {
            for (const t of turns) {
                if (t.text) continue;
                if (t.timer !== null) clearTimer(t.timer);
                t.timer = null;
                emit(t.id, "failed");
            }
            turns = turns.filter((t) => t.text);
            lastOpen = false;
        },
        reset() {
            for (const t of turns) if (t.timer !== null) clearTimer(t.timer);
            turns = [];
            early = [];
            lastOpen = false;
        },
    };
}

// ── Hybrid speech (LF-1919 option 1) ────────────────────────────────────────

/**
 * Cuts the streamed text of an answer into sentences for the Azure voice, so she
 * starts speaking after the first sentence instead of after the whole answer. A
 * sentence ends at . ! ? … : ; or a newline FOLLOWED by a space (so «1.500 €» and
 * «14:30» are not cut); `end()` speaks whatever is left. Empty pieces are dropped.
 *
 * @param {(sentence: string) => void} emit
 */
// A dot that does not end a sentence: a title or abbreviation («Sr. Silva», «Dra.»,
// «n.º», «p.ex.») or a list number at the start of a line («1. Pedir a FINE»).
// Francisco's review 23/11: the voice paused after «Sr.» and read «1.» alone.
const NOT_A_SENTENCE_END = /(?:^|[\s(«"])(?:sr|sra|srs|sras|dr|dra|drs|dras|eng|enga|engª|prof|profa|profª|av|exmo|exma|sto|sta|n\.º|nº|art|arts|aprox|p\.ex|ex|cf|pág|págs|tel|telm)\.$|(?:^|\n)\s*\d{1,2}\.$/i;

export function createSentenceStream(emit) {
    let buffer = "";
    const cut = /[.!?…:;\n](?=\s)/g;
    return {
        push(delta) {
            buffer += String(delta ?? "");
            let end = -1;
            cut.lastIndex = 0;
            for (let m = cut.exec(buffer); m; m = cut.exec(buffer)) {
                if (m[0] === "." && NOT_A_SENTENCE_END.test(buffer.slice(0, m.index + 1))) continue;
                end = m.index + 1;
            }
            if (end <= 0) return;
            const sentence = buffer.slice(0, end).trim();
            buffer = buffer.slice(end);
            if (sentence) emit(sentence);
        },
        end() {
            const rest = buffer.trim();
            buffer = "";
            if (rest) emit(rest);
        },
        reset() {
            buffer = "";
        },
    };
}

/**
 * LF-1919 hybrid: the model's text → the Azure voice, one response at a time.
 * Francisco's review 23/11 (barge-in leak): there was one sentence stream per
 * session with no response id, so after a barge-in the cancelled response's
 * late deltas were still spoken, or glued onto the next answer. Here text is
 * accepted only from the response that `started()` last and was not cancelled;
 * a new response starts from an empty buffer.
 *
 * `speak(sentence)` returns false when the voice dropped it (nothing speakable
 * after cleaning, e.g. a table rule): then nothing is awaited, so the turn can
 * end (the stuck-mic LOW: speakerIdle never came for a dropped sentence).
 */
export function createHybridSpeech(speak) {
    let active = null;
    const cancelled = new Set();
    let awaiting = false;
    const stream = createSentenceStream((sentence) => {
        if (speak(sentence) !== false) awaiting = true;
    });
    const live = (id) => id != null && id === active && !cancelled.has(id);
    return {
        /** response.created: from now on only this response's text is spoken. */
        started(id) {
            if (id !== active) stream.reset();
            active = id ?? null;
        },
        /** @returns {boolean} whether the delta was taken */
        delta(id, text) {
            if (!live(id)) return false;
            stream.push(text);
            return true;
        },
        done(id) {
            if (live(id)) stream.end();
        },
        /** Barge-in: the current response is dropped, late text of it included. */
        cancel() {
            if (active != null) cancelled.add(active);
            active = null;
            stream.reset();
            awaiting = false;
        },
        /** The voice has nothing left to say. */
        idle() {
            awaiting = false;
        },
        get awaiting() {
            return awaiting;
        },
    };
}

/** Barge-in when the Azure voice speaks: only the model's generation is cancelled (there is no WebRTC audio to clear). */
export function hybridBargeInEvents({ responseActive }) {
    return responseActive ? [{ type: "response.cancel" }] : [];
}

// ── History (LF-101111) ─────────────────────────────────────────────────────

/** A bubble with no words of its own (pending, not transcribed, failed): shown, never saved. */
export function isPlaceholderTurn(m) {
    return m.role === "user" && [USER_PENDING_TEXT, USER_UNTRANSCRIBED_TEXT, USER_FAILED_TEXT].includes(m.content);
}

/**
 * Saves the finished utterances of a voice session in the order the chat shows
 * them: one per bubble, the person's first. Her transcript can arrive after
 * Mida's answer, so an entry is saved only once every entry above it is done.
 * A reply that never finishes because the person talked over it is saved as far
 * as it got when her next turn opens. `close()` (session over) drops what is
 * still waiting and saves what is done. `save(m)` runs one at a time, in order;
 * its failures are swallowed (history is best effort, the chat already shows it).
 *
 * Each turn carries the id of the session it was spoken in (`sessionId` on the
 * bubble → `session_id`), so the server links it to that session's sources.
 *
 * @param {(m: { role: "user"|"assistant", content: string, session_id: string }) => Promise<unknown>} save
 */
export function createTurnSaver(save) {
    let queue = [];   // { id, role, content, done }, in first-seen order
    const finished = new Set();   // ids already saved or dropped: a late event never reopens them
    let chain = Promise.resolve();

    const send = (entry) => {
        finished.add(entry.id);
        // No session id (never minted): nothing to link the turn to, so it is not saved.
        if (!entry.content.trim() || isPlaceholderTurn(entry) || !entry.sessionId) return;
        const turn = { role: entry.role, content: entry.content, session_id: entry.sessionId };
        chain = chain.then(() => save(turn)).catch(() => {});
    };
    const flush = () => {
        while (queue.length && queue[0].done) send(queue.shift());
    };

    return {
        track(m) {
            if (!m || !m.id || (m.role !== "user" && m.role !== "assistant") || finished.has(m.id)) return;
            const known = queue.find((x) => x.id === m.id);
            if (known) {
                known.content = String(m.content ?? "");
                known.done = known.done || Boolean(m.done);
            } else {
                if (m.role === "user") {
                    // A new turn of hers: a reply still open above it was cut off.
                    for (const x of queue) if (x.role === "assistant") x.done = true;
                }
                queue.push({ id: m.id, role: m.role, content: String(m.content ?? ""), done: Boolean(m.done), sessionId: m.sessionId ?? null });
            }
            flush();
        },
        close() {
            for (const x of queue) if (!x.done) finished.add(x.id);
            queue = queue.filter((x) => x.done);
            flush();
            queue = [];
        },
        /** Resolves once every save sent so far has settled (tests, unmount). */
        idle: () => chain,
    };
}

// ── Incoming events ─────────────────────────────────────────────────────────

/**
 * Map one realtime server event to the handler that cares about it. Unknown
 * events are ignored (the API sends many more than we use).
 *
 * @param {object} h handlers: onResponseCreated, onResponseDone(id, usage), onAssistantDelta(id, delta),
 *   onAssistantDone(id, text), onUserCommitted(id), onUserTranscript(id, text), onUserTranscriptFailed(id, { code, message }),
 *   onSpeechStarted, onSpeechStopped,
 *   onAudioStarted, onAudioStopped, onFunctionCall({ callId, name, arguments }), onError(message)
 */
export function createRealtimeDispatcher(h) {
    const call = (name, ...args) => h[name]?.(...args);
    return (evt) => {
        if (!evt || typeof evt.type !== "string") return;
        switch (evt.type) {
            case "response.created":
                call("onResponseCreated", evt.response?.id ?? null);
                break;
            case "response.done":
                call("onResponseDone", evt.response?.id ?? null, evt.response?.usage ?? null);
                break;
            case "response.output_audio_transcript.delta":
            case "response.output_text.delta":   // hybrid: text-only output (LF-1919 option 1)
                call("onAssistantDelta", evt.response_id ?? evt.item_id ?? "rt", String(evt.delta ?? ""));
                break;
            case "response.output_audio_transcript.done":
                call("onAssistantDone", evt.response_id ?? evt.item_id ?? "rt", String(evt.transcript ?? ""));
                break;
            case "response.output_text.done":
                call("onAssistantDone", evt.response_id ?? evt.item_id ?? "rt", String(evt.text ?? ""));
                break;
            case "input_audio_buffer.committed":
                call("onUserCommitted", evt.item_id ?? "u");
                break;
            case "conversation.item.input_audio_transcription.completed":
                call("onUserTranscript", evt.item_id ?? "u", String(evt.transcript ?? "").trim(), evt.usage ?? null);
                break;
            case "conversation.item.input_audio_transcription.failed":
                call("onUserTranscriptFailed", evt.item_id ?? "u", { code: evt.error?.code ?? evt.error?.type ?? null, message: evt.error?.message ?? null });
                break;
            case "input_audio_buffer.speech_started":
                call("onSpeechStarted");
                break;
            case "input_audio_buffer.speech_stopped":
                call("onSpeechStopped");
                break;
            case "output_audio_buffer.started":
                call("onAudioStarted");
                break;
            case "output_audio_buffer.stopped":
            case "output_audio_buffer.cleared":
                call("onAudioStopped");
                break;
            case "response.function_call_arguments.done":
                call("onFunctionCall", { callId: evt.call_id, name: evt.name, arguments: evt.arguments ?? "{}" });
                break;
            case "error": {
                const raw = `${evt.error?.code ?? ""} ${evt.error?.message ?? ""}`;
                // A cancel with nothing to cancel is expected around barge-in: not an error for the person.
                if (/no active response|response_cancel_not_active/i.test(raw)) break;
                // LF-1919 (André 23/11): at barge-in the service truncates the answer at the point
                // it thinks was played; when that is past the end of the audio it reports
                // «Audio content of 5550ms is already shorter than 5820ms». Nothing was lost (the
                // whole answer was played), so it is not an error for the person either. The
                // client never sends conversation.item.truncate, so there is no audio_end_ms of
                // ours to clamp.
                if (/already shorter than/i.test(raw)) break;
                // Anything else: the person gets a sentence in Portuguese; the service's own
                // text (English, internal) goes only to the console.
                call("onError", REALTIME_ERROR_MESSAGE, evt.error?.message || evt.error?.code || "");
                break;
            }
            default:
                break;
        }
    };
}
