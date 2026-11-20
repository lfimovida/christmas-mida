// LF-1919 — the pure half of Mida's gpt-realtime voice (useMidaRealtimeVoice.js).
//
// Everything here is plain data in, plain data out, so it can be tested with
// `node --test` without a browser, a microphone or Azure: which realtime event
// means what, when a tool turn may continue, what barge-in sends, and how the
// loudness of her voice becomes a mouth shape for the avatar.

/** The data channel the realtime API listens on (Azure and OpenAI GA). */
export const DATA_CHANNEL = "oai-events";

/** Our own endpoints: the ephemeral session and the server-side tool runner. */
export const SESSION_URL = "/web-api/mida/realtime/session";
export const TOOL_URL = "/web-api/mida/realtime/tool";

// ── Lip-sync from amplitude ─────────────────────────────────────────────────
// gpt-realtime sends no visemes. The avatar's mouth is driven by Azure viseme
// ids (MidaModel.applyViseme: 0 = silence, anything else opens a morph), so the
// level of the remote audio is mapped onto a few of those ids, from closed to
// wide open: 0 silence, 21 lips nearly closed (p/b/m), 4 (ɛ) half open,
// 1 (ə/ʌ) open, 2 (ɑ) wide open.
export const SILENCE_LEVEL = 0.015;
const LEVELS = [
    [0.04, 21],
    [0.08, 4],
    [0.14, 1],
];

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
export function amplitudeToViseme(level) {
    const n = Number(level);
    if (!Number.isFinite(n) || n < SILENCE_LEVEL) return 0;
    for (const [limit, id] of LEVELS) {
        if (n < limit) return id;
    }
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

// ── Incoming events ─────────────────────────────────────────────────────────

/**
 * Map one realtime server event to the handler that cares about it. Unknown
 * events are ignored (the API sends many more than we use).
 *
 * @param {object} h handlers: onResponseCreated, onResponseDone, onAssistantDelta(id, delta),
 *   onAssistantDone(id, text), onUserTranscript(id, text), onSpeechStarted, onSpeechStopped,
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
                call("onResponseDone", evt.response?.id ?? null);
                break;
            case "response.output_audio_transcript.delta":
                call("onAssistantDelta", evt.response_id ?? evt.item_id ?? "rt", String(evt.delta ?? ""));
                break;
            case "response.output_audio_transcript.done":
                call("onAssistantDone", evt.response_id ?? evt.item_id ?? "rt", String(evt.transcript ?? ""));
                break;
            case "conversation.item.input_audio_transcription.completed":
                call("onUserTranscript", evt.item_id ?? "u", String(evt.transcript ?? "").trim());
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
            case "error":
                // A cancel with nothing to cancel is expected around barge-in: not an error for the person.
                if (/no active response|response_cancel_not_active/i.test(`${evt.error?.code ?? ""} ${evt.error?.message ?? ""}`)) break;
                call("onError", evt.error?.message || "Erro na voz em tempo real.");
                break;
            default:
                break;
        }
    };
}
