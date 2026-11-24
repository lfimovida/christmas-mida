import { useCallback, useEffect, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";
import {
    userTurnMessage,
    amplitudeToViseme,
    bargeInEvents,
    createHybridSpeech,
    hybridBargeInEvents,
    createRealtimeDispatcher,
    createSpeechTranscriptMatcher,
    createToolTurn,
    DATA_CHANNEL,
    lipsyncThresholds,
    MANUAL_TURN_EVENTS,
    rmsFromTimeDomain,
    SESSION_REQUEST_TIMEOUT_MS,
    SESSION_URL,
    TRANSCRIBER_READY_MAX_MS,
    timeoutMs,
    TOOL_URL,
    REPORT_URL,
    USAGE_URL,
    usagePayload,
    transcriptionUsagePayload,
    wantsSpeechFallback,
} from "./realtimeVoice";

// LF-1919 — Mida's voice through Azure OpenAI gpt-realtime, chosen by
// MIDA_VOICE_ENGINE=realtime (page prop `midaRealtime`). Speech-to-speech over
// WebRTC: the browser sends the microphone and plays her voice; there is no
// separate recogniser, chat round-trip or synthesiser.
//
// Same surface as useMidaAzureVoice so MidaWidget can swap tiers:
//   { sttSupported, ttsSupported, listening, speaking, error, startListening,
//     stopListening, toggleListening, speak, speakNext, cancelSpeech }
// with these differences, all on purpose:
//  - startListening OPENS the realtime session (mic + peer); stopListening closes
//    it. Push-to-talk (not `continuous`) closes it once her answer has played.
//  - onTranscript is never called: what the person says goes to the model, not to
//    the chat (that would answer twice). Both sides of the conversation reach the
//    widget through onRealtimeMessage instead, to be shown like the chat.
//  - speak/speakNext do nothing and ttsSupported is false: typed answers come from
//    the chat and are not re-voiced by the realtime model (it would paraphrase them).
//  - No visemes: onViseme is driven by the loudness of her audio (AnalyserNode).
//
// The resource key never reaches the browser: /web-api/mida/realtime/session
// returns an ephemeral secret, used once for the SDP exchange. Tools run on the
// server (/web-api/mida/realtime/tool) with the chat's role scoping; a write is
// only ever previewed there.
//
// Everything tunable (MIDA_REALTIME_*) arrives in the session response: turn
// detection (`none` = the mic button ends each turn: toggleListening commits it),
// the SDP and tool timeouts, the lip-sync thresholds and the fallback. With
// fallback `speech`, a session that cannot be minted or a WebRTC link that never
// comes up calls onFallback(), and the widget switches to today's speech chain.

/**
 * @param {{
 *   onViseme?: (visemeId: number, ms: number) => void,
 *   onSpeechEnd?: () => void,
 *   onRealtimeMessage?: (m: { id: string, role: "user"|"assistant", content: string, done: boolean }) => void,
 *   onFallback?: (reason: string) => void,
 *   continuous?: boolean,
 * }} opts
 */
export function useMidaRealtimeVoice({ onViseme, onSpeechEnd, onRealtimeMessage, onFallback, continuous = false, speaker = null, conversationId = null, onAction = null } = {}) {
    const [listening, setListening] = useState(false);
    const [speaking, setSpeaking] = useState(false);
    const [error, setError] = useState(null);

    const onVisemeRef = useRef(onViseme);
    onVisemeRef.current = onViseme;
    const onSpeechEndRef = useRef(onSpeechEnd);
    onSpeechEndRef.current = onSpeechEnd;
    const onMessageRef = useRef(onRealtimeMessage);
    onMessageRef.current = onRealtimeMessage;
    const onFallbackRef = useRef(onFallback);
    onFallbackRef.current = onFallback;
    // LF-1953 part 3: the person's conversation (async getter) and where a write preview's
    // server-rendered block goes, so the chat shows «Confirmar M-XXXX» for it.
    const conversationIdRef = useRef(conversationId);
    conversationIdRef.current = conversationId;
    const onActionRef = useRef(onAction);
    onActionRef.current = onAction;
    const continuousRef = useRef(continuous);
    continuousRef.current = continuous;
    // LF-1919 option 1 (hybrid, session `speech: azure`): the chain's Azure voice
    // ({ speakNext, cancelSpeech }) speaks the model's text, sentence by sentence.
    // LF-1919 FAIL 1 (session `user_transcription: speech`): its recogniser
    // ({ transcribe }) writes down what the person says, in either engine.
    const speakerRef = useRef(speaker);
    speakerRef.current = speaker;

    // One live session at a time: { pc, channel, mic, audio, ctx, raf, turn }.
    const sessionRef = useRef(null);
    // A start that is overtaken (stop, unmount, a second start) gives up when it resumes.
    const generationRef = useRef(0);
    // LF-101160: a start in flight (session POST, microphone, WebRTC). sessionRef is set only
    // after the microphone, so it alone let a second tap mint a second session (DEV: a 503 4 s
    // after a good one).
    const startingRef = useRef(null);
    const speakingRef = useRef(false);
    // Assistant transcript per response, accumulated from the deltas.
    const transcriptsRef = useRef(new Map());

    const setSpeakingBoth = (value) => {
        speakingRef.current = value;
        setSpeaking(value);
    };

    const send = (session, event) => {
        if (session?.channel?.readyState === "open") session.channel.send(JSON.stringify(event));
    };

    const stopMouth = (session) => {
        if (session?.raf != null) cancelAnimationFrame(session.raf);
        if (session) session.raf = null;
        onVisemeRef.current?.(0, 0);
    };

    /** Tear everything down: tracks, peer, data channel, audio graph. Safe to call twice. */
    const closeSession = useCallback(() => {
        generationRef.current += 1;
        const session = sessionRef.current;
        sessionRef.current = null;
        transcriptsRef.current.clear();
        if (session?.speech === "azure") speakerRef.current?.cancelSpeech?.();
        if (session) {
            session.stopTranscriber?.();
            session.stopTranscriber = null;
            session.matcher?.reset();
            stopMouth(session);
            session.turn?.reset();
            try {
                session.channel?.close();
            } catch {
                /* already closed */
            }
            session.mic?.getTracks().forEach((track) => track.stop());
            try {
                session.pc?.getSenders?.().forEach((sender) => sender.track?.stop());
                session.pc?.close();
            } catch {
                /* already closed */
            }
            if (session.audio) {
                session.audio.srcObject = null;
                session.audio.remove?.();
            }
            session.ctx?.close?.().catch?.(() => {});
        }
        setListening(false);
        if (speakingRef.current) setSpeakingBoth(false);
    }, []);

    // An explicit stop also ends a start in flight (it goes stale), so the next tap starts again.
    const stopListening = useCallback(() => {
        startingRef.current = null;
        closeSession();
    }, [closeSession]);

    /** Barge-in or an explicit stop: she stops talking, the session stays open. */
    const cancelSpeech = useCallback(() => {
        const session = sessionRef.current;
        if (session?.speech === "azure") {
            hybridBargeInEvents({ responseActive: session.turn.responseActive }).forEach((event) => send(session, event));
            session.hybrid?.cancel();
            speakerRef.current?.cancelSpeech?.();
            stopMouth(session);
        } else if (session) {
            bargeInEvents({ responseActive: session.turn.responseActive, speaking: speakingRef.current })
                .forEach((event) => send(session, event));
            stopMouth(session);
        } else {
            onVisemeRef.current?.(0, 0);
        }
        if (speakingRef.current) setSpeakingBoth(false);
    }, []);


    /** She finished speaking (WebRTC audio stopped, or the Azure voice went idle at the end of the answer). */
    const finishSpeech = (session) => {
        if (sessionRef.current !== session) return;
        setSpeakingBoth(false);
        stopMouth(session);
        onSpeechEndRef.current?.();
        // Push-to-talk with voice detection: one question, one answer, then the
        // mic is released. Manual turns keep the session (the button drives it).
        if (!continuousRef.current && !session.manual && session.turn.pending === 0 && !session.turn.responseActive) closeSession();
    };

    /**
     * hybrid: the Azure voice has nothing left to say (MidaWidget forwards the
     * Azure hook's onSpeechEnd). Between two sentences of an answer still being
     * written this only lowers `speaking`; after the last one it ends the turn.
     */
    const speakerIdle = useCallback(() => {
        const session = sessionRef.current;
        if (!session || session.speech !== "azure") return;
        session.hybrid?.idle();
        if (session.turn.responseActive || session.turn.pending > 0) {
            if (speakingRef.current) setSpeakingBoth(false);
            return;
        }
        finishSpeech(session);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    /** Loudness of her voice → the avatar's mouth, every frame, only while she speaks. */
    const startMouth = (session) => {
        if (!session.analyser || session.raf != null) return;
        const frame = new Uint8Array(session.analyser.fftSize);
        let last = -1;
        const tick = () => {
            if (sessionRef.current !== session) return;
            session.analyser.getByteTimeDomainData(frame);
            const id = speakingRef.current ? amplitudeToViseme(rmsFromTimeDomain(frame), session.lipsync) : 0;
            if (id !== last) {
                last = id;
                onVisemeRef.current?.(id, 0);
            }
            session.raf = requestAnimationFrame(tick);
        };
        session.raf = requestAnimationFrame(tick);
    };

    const runTool = async (session, { callId, name, arguments: args }) => {
        session.turn.callStarted();
        let output;
        try {
            let conversation_id = null;
            try {
                conversation_id = (await conversationIdRef.current?.()) ?? null;
            } catch {
                conversation_id = null;   // no conversation: the preview is only spoken («peça por escrito»)
            }
            const body = { name, arguments: args, call_id: callId, session_id: session.id };
            if (Number.isInteger(conversation_id)) body.conversation_id = conversation_id;
            const res = await window.axios.post(apiUrl(TOOL_URL), body, { timeout: session.toolTimeoutMs });
            output = res.data?.output ?? JSON.stringify({ error: "Sem resposta." });
            if (res.data?.action && sessionRef.current === session) onActionRef.current?.(res.data.action);
        } catch (e) {
            output = JSON.stringify({ error: e?.response?.data?.message || "Não foi possível consultar esta informação." });
        }
        if (sessionRef.current !== session) return;   // closed while the tool ran
        session.turn.callFinished(callId, output);
    };

    const startSession = useCallback(async () => {
        const generation = ++generationRef.current;
        const stale = () => generation !== generationRef.current;
        setError(null);
        const session = {
            pc: null, channel: null, mic: null, audio: null, ctx: null, analyser: null, raf: null, turn: null,
            // From the session response (MIDA_REALTIME_*); defaults until it arrives.
            lipsync: lipsyncThresholds(null), toolTimeoutMs: 60000, manual: false, fallback: null, connected: false,
            transcription: true,
            // LF-1919 FAIL 1: `speech` = the Azure Speech recogniser writes the person's turns.
            userTranscription: "realtime", matcher: null, stopTranscriber: null,
            // hybrid: who speaks, the sentence stream and whether a sentence is still being spoken.
            speech: "realtime", hybrid: null,
            // LF-101111: the server's id for this session (tool sources + saved turns).
            id: null,
        };
        // LF-1919 (t34): a failed transcription said nothing about why (the DEV case was a
        // missing deployment). The code and Azure's message go to the console and, once per
        // session, to the server log; never the audio or any words of the person.
        const reportTranscriptionFailure = (failure) => {
            const code = String(failure?.code ?? "").slice(0, 100);
            const message = String(failure?.message ?? "").slice(0, 300);
            console.warn("[Mida voz] transcrição falhou", code || "(sem código)", message);
            if (session.transcriptionReported) return;
            session.transcriptionReported = true;
            window.axios.post(apiUrl(REPORT_URL), { kind: "transcription_failed", code, message }, { timeout: SESSION_REQUEST_TIMEOUT_MS }).catch(() => {});
        };
        // MIDA_REALTIME_FALLBACK=speech: hand over to today's speech chain instead of failing.
        // WebRTC never came up after a good mint: tell the server's breaker (it counts
        // one report per person per cooldown), whatever the fallback setting.
        let failureSent = false;
        const reportWebrtcFailure = () => {
            if (failureSent) return;
            failureSent = true;
            window.axios.post(apiUrl(REPORT_URL), { kind: "webrtc_failed" }, { timeout: SESSION_REQUEST_TIMEOUT_MS }).catch(() => {});
        };
        const fallBack = (body, reason) => {
            if (stale() || !wantsSpeechFallback(body)) return false;
            if (sessionRef.current === session) closeSession();
            else session.mic?.getTracks().forEach((track) => track.stop());
            onFallbackRef.current?.(reason);
            return true;
        };

        let data;
        let negotiating = false;   // from the SDP offer on: a failure here is WebRTC failing
        try {
            if (!navigator.mediaDevices?.getUserMedia || typeof RTCPeerConnection === "undefined") {
                throw new Error("Este browser não suporta voz em tempo real.");
            }
            // LF-101160: the Speech token and SDK load while the session is minted, so the
            // recogniser is not still fetching them when the person starts talking.
            if (speakerRef.current?.transcribe) speakerRef.current?.prewarm?.();
            try {
                ({ data } = await window.axios.post(apiUrl(SESSION_URL), null, { timeout: SESSION_REQUEST_TIMEOUT_MS }));
            } catch (e) {
                // The 503 says which fallback applies; nothing at all (network) is no session either.
                if (fallBack(e?.response?.data ?? null, "mint")) return;
                throw e;
            }
            if (stale()) return;
            session.lipsync = lipsyncThresholds(data.lipsync);
            session.toolTimeoutMs = timeoutMs(data.tool_timeout_ms, 60000);
            session.manual = data.turn_detection === "none";
            session.transcription = data.transcription !== false;
            if (data.user_transcription === "speech") {
                // Without the chain's voice here (no Speech key on this page) nobody can
                // transcribe: the bubble says «(mensagem de voz)» instead of waiting.
                session.userTranscription = speakerRef.current?.transcribe ? "speech" : "none";
                if (session.userTranscription === "none") session.transcription = false;
            }
            session.speech = data.speech === "azure" && speakerRef.current?.speakNext ? "azure" : "realtime";
            // LF-1919: the Azure voice fetches its token and SDK now, while the person is
            // still speaking, not when the first sentence of the answer is already waiting.
            if (session.speech === "azure") speakerRef.current?.prewarm?.();
            session.hybrid = createHybridSpeech((sentence) => {
                if (sessionRef.current !== session) return false;
                if (speakerRef.current?.speakNext?.(sentence) === false) return false;
                if (!speakingRef.current) setSpeakingBoth(true);
                return true;
            });
            session.id = typeof data.session_id === "string" ? data.session_id : null;
            session.fallback = data.fallback ?? null;
            const mic = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
                video: false,
            });
            if (stale()) {
                mic.getTracks().forEach((track) => track.stop());
                return;
            }
            session.mic = mic;
            sessionRef.current = session;
            if (session.userTranscription === "speech") {
                session.matcher = createSpeechTranscriptMatcher((itemId, stage, text) => {
                    if (sessionRef.current !== session) return;
                    onMessageRef.current?.({ ...userTurnMessage(itemId, stage, { text }), sessionId: session.id });
                });
                const onTranscriberError = (failure) => {
                    if (sessionRef.current !== session) return;
                    session.matcher?.fail();
                    // Later turns say so at once instead of waiting for words that will not come.
                    session.transcription = false;
                    reportTranscriptionFailure(failure);
                };
                const keepStop = (stop) => {
                    if (sessionRef.current === session) session.stopTranscriber = stop;
                    else stop();
                };
                const transcriberReady = speakerRef.current.transcribe(mic, { onPhrase: (text) => session.matcher?.phrase(text), onError: onTranscriberError, onStop: keepStop })
                    .then(keepStop)
                    .catch((e) => onTranscriberError({ code: "speech_unavailable", message: e?.response?.status ? `HTTP ${e.response.status}` : String(e?.message ?? e) }));
                // LF-101160 (DEV: «Quantas notificações tenho por ler?» saved as «Notas
                // notificações têm que perder.»): the recogniser connected only after the
                // person had started talking, so the first words were lost. The voice
                // connects once it is listening, never later than TRANSCRIBER_READY_MAX_MS.
                await Promise.race([transcriberReady, new Promise((resolve) => setTimeout(resolve, TRANSCRIBER_READY_MAX_MS))]);
                if (stale()) return;
            }

            const pc = new RTCPeerConnection();
            session.pc = pc;
            session.turn = createToolTurn((event) => send(session, event));

            // Her voice: played by an <audio> element, measured by an AnalyserNode
            // (not connected to the speakers, so nothing plays twice).
            const audio = document.createElement("audio");
            audio.autoplay = true;
            session.audio = audio;
            pc.ontrack = (e) => {
                const [stream] = e.streams;
                audio.srcObject = stream;
                try {
                    const Ctx = window.AudioContext || window.webkitAudioContext;
                    if (Ctx && stream) {
                        session.ctx = new Ctx();
                        session.analyser = session.ctx.createAnalyser();
                        session.analyser.fftSize = 1024;
                        session.ctx.createMediaStreamSource(stream).connect(session.analyser);
                    }
                } catch {
                    /* no lip-sync, the voice still plays */
                }
            };
            mic.getTracks().forEach((track) => pc.addTrack(track, mic));

            const channel = pc.createDataChannel(DATA_CHANNEL);
            session.channel = channel;
            const dispatch = createRealtimeDispatcher({
                onResponseCreated: (id) => {
                    session.turn.responseStarted();
                    if (session.speech === "azure") session.hybrid.started(id);
                },
                onResponseDone: (_id, usage) => {
                    session.turn.responseDone();
                    // hybrid: the answer's text is complete; if the voice already finished it, the turn is over.
                    if (session.speech === "azure" && !session.hybrid.awaiting) finishSpeech(session);
                    // The audio goes browser → Azure, so only the browser sees the usage:
                    // it is reported (fire and forget) and recorded as client-reported.
                    const body = usagePayload(usage);
                    if (body) window.axios.post(apiUrl(USAGE_URL), body, { timeout: session.toolTimeoutMs }).catch(() => {});
                },
                onAssistantDelta: (id, delta) => {
                    if (session.speech === "azure") session.hybrid.delta(id, delta);
                    const text = (transcriptsRef.current.get(id) || "") + delta;
                    transcriptsRef.current.set(id, text);
                    onMessageRef.current?.({ id: `rt-${id}`, role: "assistant", content: text, done: false, sessionId: session.id });
                },
                onAssistantDone: (id, text) => {
                    if (session.speech === "azure") session.hybrid.done(id);
                    const final = text || transcriptsRef.current.get(id) || "";
                    transcriptsRef.current.delete(id);
                    if (final) onMessageRef.current?.({ id: `rt-${id}`, role: "assistant", content: final, done: true, sessionId: session.id });
                },
                // The person's bubble opens on commit (above her reply) and fills on the transcript.
                onUserCommitted: (id) => {
                    onMessageRef.current?.({ ...userTurnMessage(id, "committed", { transcription: session.transcription }), sessionId: session.id });
                    if (session.transcription) session.matcher?.committed(id);
                },
                onUserTranscript: (id, text, usage) => {
                    onMessageRef.current?.({ ...userTurnMessage(id, "completed", { text }), sessionId: session.id });
                    // The transcription model's own tokens (recorded under that model).
                    const body = transcriptionUsagePayload(usage);
                    if (body) window.axios.post(apiUrl(USAGE_URL), body, { timeout: session.toolTimeoutMs }).catch(() => {});
                },
                onUserTranscriptFailed: (id, failure) => {
                    onMessageRef.current?.({ ...userTurnMessage(id, "failed"), sessionId: session.id });
                    reportTranscriptionFailure(failure);
                },
                // Barge-in: the person talks over her.
                onSpeechStarted: () => {
                    session.matcher?.speechStarted();
                    if (speakingRef.current || session.turn.responseActive) cancelSpeech();
                },
                onAudioStarted: () => {
                    setSpeakingBoth(true);
                    startMouth(session);
                },
                onAudioStopped: () => finishSpeech(session),
                onFunctionCall: (call) => {
                    void runTool(session, call);
                },
                onError: (message, detail) => {
                    if (detail) console.warn("[Mida realtime]", detail);
                    setError(message);
                },
            });
            channel.addEventListener("message", (e) => {
                let evt = null;
                try {
                    evt = JSON.parse(e.data);
                } catch {
                    return;
                }
                dispatch(evt);
            });

            negotiating = true;
            const offer = await pc.createOffer();
            await pc.setLocalDescription(offer);
            const abort = new AbortController();
            const timer = setTimeout(() => abort.abort(), timeoutMs(data.connect_timeout_ms, 15000));
            let sdp;
            try {
                sdp = await fetch(data.calls_url, {
                    method: "POST",
                    body: offer.sdp,
                    headers: { Authorization: `Bearer ${data.client_secret}`, "Content-Type": "application/sdp" },
                    signal: abort.signal,
                });
            } finally {
                clearTimeout(timer);
            }
            if (stale()) return;
            if (!sdp.ok) throw new Error(`A voz em tempo real recusou a ligação (${sdp.status}).`);
            await pc.setRemoteDescription({ type: "answer", sdp: await sdp.text() });
            if (stale()) return;
            pc.onconnectionstatechange = () => {
                if (sessionRef.current !== session) return;
                if (pc.connectionState === "connected") session.connected = true;
                if (["failed", "closed", "disconnected"].includes(pc.connectionState)) {
                    // Never came up: WebRTC is the failure, so the fallback applies.
                    if (!session.connected) reportWebrtcFailure();
                    if (!session.connected && fallBack(data, "webrtc")) return;
                    setError("A ligação de voz caiu.");
                    closeSession();
                }
            };
            setListening(true);
        } catch (e) {
            // A refused or timed-out SDP exchange is WebRTC failing too.
            if (negotiating && !stale()) reportWebrtcFailure();
            if (negotiating && fallBack(data, "webrtc")) return;
            const overtaken = stale();
            if (sessionRef.current === session) closeSession();
            else session.mic?.getTracks().forEach((track) => track.stop());
            if (overtaken) return;   // stopped or unmounted meanwhile: not an error to show
            setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
            setListening(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [closeSession, cancelSpeech]);

    const startListening = useCallback(async () => {
        if (sessionRef.current || startingRef.current) return;
        // t43 LOW-1 on #1684: a token per start, so a stale start's finally never clears a newer one's flag.
        const token = {};
        startingRef.current = token;
        try {
            await startSession();
        } finally {
            if (startingRef.current === token) startingRef.current = false;
        }
    }, [startSession]);

    const toggleListening = useCallback(() => {
        const session = sessionRef.current;
        if (!session) {
            startListening();
            return;
        }
        if (!session.manual) {
            stopListening();
            return;
        }
        // MIDA_REALTIME_TURN_DETECTION=none: the button ends the turn (commit + answer,
        // mic muted while she answers) and the next press opens the mic again.
        const tracks = session.mic?.getAudioTracks?.() ?? [];
        const live = tracks.some((track) => track.enabled);
        if (live) {
            MANUAL_TURN_EVENTS.forEach((event) => send(session, event));
            tracks.forEach((track) => { track.enabled = false; });
            setListening(false);
        } else {
            if (speakingRef.current || session.turn.responseActive) cancelSpeech();
            // No voice detection, so no speech_started: reopening the mic is where a new turn begins.
            session.matcher?.speechStarted();
            tracks.forEach((track) => { track.enabled = true; });
            setListening(true);
        }
    }, [startListening, stopListening, cancelSpeech]);

    // Typed answers are not re-voiced by the realtime model (see the header).
    const speak = useCallback(() => {}, []);
    const speakNext = useCallback(() => {}, []);
    // Same surface as the Azure voice: there is nothing to warm up here.
    const prewarm = useCallback(() => {}, []);

    // Unmount: release the microphone and the peer.
    useEffect(() => () => closeSession(), [closeSession]);

    return {
        sttSupported: true,
        ttsSupported: false,
        listening,
        speaking,
        error,
        startListening,
        stopListening,
        toggleListening,
        speak,
        speakNext,
        cancelSpeech,
        prewarm,
        speakerIdle,
    };
}
