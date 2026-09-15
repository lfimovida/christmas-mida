import { useCallback, useEffect, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";
import { stripMarkdownForSpeech } from "./speechText";

// Tier-2 voice for Mida: Azure Speech (neural pt-PT voice + cloud recognition),
// used when the backend reports `midaSpeech: true`. The browser talks to Azure
// directly with a short-lived token minted by /web-api/mida/speech/token, so the
// subscription key never leaves the server. The SDK (~1 MB) is imported lazily
// the first time voice is actually used, so text-only users never download it.
//
// Same surface as useMidaVoice (browser tier) so MidaWidget can swap tiers:
//   { sttSupported, ttsSupported, listening, speaking, toggleListening,
//     startListening, stopListening, speak, cancelSpeech }
// plus `onViseme(id, audioOffsetMs)` — Azure emits viseme events while it
// synthesises; the widget forwards them to the avatar for lip-sync.

export const AZURE_LANG = "pt-PT";

const escapeXml = (s) =>
    s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");

/**
 * SSML for one utterance.
 * - `<lang>` is added only for a voice whose own locale is not pt-PT: the high-definition
 *   multilingual voices speak European Portuguese as a secondary locale and need to be told,
 *   while the native pt-PT voices reject the tag.
 * - `<mstts:express-as>` carries an emotion style when the chosen voice supports one (the
 *   MAI-Voice-2 family does; the plain pt-PT voices do not), which is what stops her sounding flat.
 */
export function buildSsml(text, voice, style = null, rate = "0%", pitch = "0%") {
    // Rate and pitch are the only expressive controls the pt-PT voices accept; the catalogue in
    // config/services.php pairs a voice with the values that make it sound less mechanical.
    const body = `<prosody rate="${rate}" pitch="${pitch}">${escapeXml(text)}</prosody>`;
    const isNative = String(voice).startsWith("pt-PT");
    const localised = isNative ? body : `<lang xml:lang="${AZURE_LANG}">${body}</lang>`;
    const expressive = style ? `<mstts:express-as style="${style}">${localised}</mstts:express-as>` : localised;
    return (
        `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" ` +
        `xmlns:mstts="https://www.w3.org/2001/mstts" xml:lang="${AZURE_LANG}">` +
        `<voice name="${voice}">${expressive}</voice></speak>`
    );
}

let sdkPromise = null;
const loadSdk = () => {
    if (!sdkPromise) sdkPromise = import("microsoft-cognitiveservices-speech-sdk");
    return sdkPromise;
};

/**
 * @param {{ onTranscript?: (text: string) => void, onViseme?: (visemeId: number, audioOffsetMs: number) => void, onSpeechEnd?: () => void }} opts
 */
export function useMidaAzureVoice({ onTranscript, onViseme, onSpeechEnd, continuous = false } = {}) {
    const [listening, setListening] = useState(false);
    const [speaking, setSpeaking] = useState(false);
    const [error, setError] = useState(null);

    const onTranscriptRef = useRef(onTranscript);
    onTranscriptRef.current = onTranscript;
    const onVisemeRef = useRef(onViseme);
    onVisemeRef.current = onViseme;
    const onSpeechEndRef = useRef(onSpeechEnd);
    onSpeechEndRef.current = onSpeechEnd;

    // { token, region, voice, expiresAt } — Azure tokens live 10 min; refresh at 9.
    const tokenRef = useRef(null);
    const recognizerRef = useRef(null);
    const microphoneStreamRef = useRef(null);
    const listeningGenerationRef = useRef(0);
    const synthRef = useRef(null);
    const playerRef = useRef(null);
    // Azure delivers every viseme up-front with an audio offset, long before the
    // corresponding audio plays. Firing them on setTimeout drifts against the real
    // playback clock and, worse, keeps firing while playback stalls — the mouth kept
    // moving during pauses. Instead we keep the list and sample it each frame against
    // the <audio> element's own currentTime, which stops when the audio stops.
    const visemeListRef = useRef([]);
    const visemeRafRef = useRef(null);
    // Streaming replies arrive sentence by sentence, so utterances must QUEUE instead of each one
    // cancelling the last. speak() plays immediately (a whole answer); speakNext() enqueues.
    const queueRef = useRef([]);
    const playingRef = useRef(false);
    // One synthesis in flight at a time. Speaking a streamed reply sentence by sentence opens a
    // synthesiser per sentence; closing one whose websocket is still connecting made the SDK log
    // "Websocket not ready" and drop the message. A generation counter lets a cancelled utterance
    // recognise that it is stale instead of tearing down a socket mid-handshake.
    const speakGenRef = useRef(0);

    const getToken = useCallback(async () => {
        const t = tokenRef.current;
        if (t && t.expiresAt > Date.now()) return t;
        const res = await window.axios.post(apiUrl("/web-api/mida/speech/token"));
        const fresh = { ...res.data, expiresAt: Date.now() + 9 * 60 * 1000 };
        tokenRef.current = fresh;
        return fresh;
    }, []);

    const makeConfig = useCallback(async () => {
        const [sdk, t] = await Promise.all([loadSdk(), getToken()]);
        const cfg = sdk.SpeechConfig.fromAuthorizationToken(t.token, t.region);
        cfg.speechRecognitionLanguage = AZURE_LANG;
        cfg.speechSynthesisLanguage = AZURE_LANG;
        cfg.speechSynthesisVoiceName = t.voice;
        return { sdk, cfg, voice: t.voice, style: t.style || null, rate: t.rate || '0%', pitch: t.pitch || '0%' };
    }, [getToken]);

    const stopVisemeClock = () => {
        if (visemeRafRef.current !== null) cancelAnimationFrame(visemeRafRef.current);
        visemeRafRef.current = null;
        visemeListRef.current = [];
    };

    const cancelSpeech = useCallback(() => {
        queueRef.current = [];
        playingRef.current = false;
        speakGenRef.current += 1;      // anything in flight is now stale
        stopVisemeClock();
        try {
            playerRef.current?.pause();
            playerRef.current?.close?.();
        } catch {
            /* already closed */
        }
        playerRef.current = null;
        const stale = synthRef.current;
        synthRef.current = null;
        if (stale) {
            // Deferred: closing inside the SDK's own callback stack is what produces
            // "Websocket not ready". A tick later the handshake has settled either way.
            setTimeout(() => {
                try {
                    stale.close();
                } catch {
                    /* already closed, or never finished connecting */
                }
            }, 0);
        }
        setSpeaking(false);
        onVisemeRef.current?.(0, 0);
    }, []);

    const releaseMicrophone = useCallback((stream = microphoneStreamRef.current) => {
        if (microphoneStreamRef.current === stream) microphoneStreamRef.current = null;
        stream?.getTracks().forEach((track) => track.stop());
    }, []);

    const stopListening = useCallback(() => {
        listeningGenerationRef.current += 1;
        const r = recognizerRef.current;
        const stream = microphoneStreamRef.current;
        if (r) {
            const closeRecognizer = () => {
                try {
                    r.close();
                } finally {
                    releaseMicrophone(stream);
                }
            };
            try {
                r.stopContinuousRecognitionAsync(
                    closeRecognizer,
                    closeRecognizer
                );
            } catch {
                closeRecognizer();
            }
            recognizerRef.current = null;
        } else {
            releaseMicrophone(stream);
        }
        setListening(false);
    }, [releaseMicrophone]);

    // `continuous` keeps the microphone open across turns (hands-free mode) and enables BARGE-IN:
    // while Mida is speaking, the first words the user says cut her off, the way a person would be
    // interrupted. Without it you have to wait for her to finish, which is what makes an assistant
    // feel like a phone menu.
    const continuousRef = useRef(continuous);
    continuousRef.current = continuous;
    const speakingRef = useRef(false);
    speakingRef.current = speaking;

    const startListening = useCallback(async () => {
        if (recognizerRef.current) return;
        const generation = ++listeningGenerationRef.current;
        if (!continuousRef.current) cancelSpeech(); // push-to-talk: never talk over her
        setError(null);
        let stream = null;
        try {
            const { sdk, cfg } = await makeConfig();
            let audio;
            if (navigator.mediaDevices?.getUserMedia) {
                stream = await navigator.mediaDevices.getUserMedia({
                    audio: {
                        echoCancellation: true,
                        noiseSuppression: true,
                        autoGainControl: true,
                    },
                    video: false,
                });
                if (generation !== listeningGenerationRef.current) {
                    releaseMicrophone(stream);
                    return;
                }
                microphoneStreamRef.current = stream;
                audio = sdk.AudioConfig.fromStreamInput(stream);
            } else {
                audio = sdk.AudioConfig.fromDefaultMicrophoneInput();
            }
            const recognizer = new sdk.SpeechRecognizer(cfg, audio);
            recognizerRef.current = recognizer;
            setListening(true);

            // Interim results are what make barge-in feel instant: we cut her audio on the first
            // few recognised characters instead of waiting for the sentence to be finalised.
            // The threshold and the "is she still speaking" check keep her own voice, picked up by
            // the microphone despite the browser's echo cancellation, from interrupting her.
            recognizer.recognizing = (_s, e) => {
                if (!continuousRef.current || !speakingRef.current) return;
                const partial = (e.result?.text || "").trim();
                if (partial.length >= 4) {
                    cancelSpeech();
                    onVisemeRef.current?.(0, 0);
                }
            };

            recognizer.recognized = (_s, e) => {
                if (e.result?.reason === sdk.ResultReason.RecognizedSpeech) {
                    const text = (e.result.text || "").trim();
                    // Hands-free keeps the microphone open for the next turn; push-to-talk stops here.
                    if (!continuousRef.current) stopListening();
                    if (text) onTranscriptRef.current?.(text);
                }
            };
            recognizer.canceled = (_s, e) => {
                if (e.reason === sdk.CancellationReason.Error) {
                    setError(e.errorDetails || "Erro no reconhecimento de voz.");
                }
                stopListening();
            };
            // In hands-free mode a session can end on its own (long silence); reopen it so the
            // conversation does not die quietly.
            recognizer.sessionStopped = () => {
                if (continuousRef.current) {
                    stopListening();
                    setTimeout(() => {
                        if (continuousRef.current) startListeningRef.current?.();
                    }, 250);
                } else {
                    stopListening();
                }
            };
            recognizer.startContinuousRecognitionAsync(undefined, (err) => {
                setError(String(err));
                stopListening();
            });
        } catch (e) {
            releaseMicrophone(stream);
            setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
            setListening(false);
            recognizerRef.current = null;
        }
    }, [makeConfig, cancelSpeech, stopListening, releaseMicrophone]);

    // startListening refers to itself through this ref (session restart above).
    const startListeningRef = useRef(null);
    startListeningRef.current = startListening;

    const toggleListening = useCallback(() => {
        if (recognizerRef.current) stopListening();
        else startListening();
    }, [startListening, stopListening]);

    const speakOne = useCallback(
        async (text) => {
            const clean = stripMarkdownForSpeech(text);
            if (!clean) return;
            setError(null);
            const gen = ++speakGenRef.current;
            try {
                const { sdk, cfg, voice, style, rate, pitch } = await makeConfig();
                if (gen !== speakGenRef.current) return;   // cancelled while the token was fetched
                const player = new sdk.SpeakerAudioDestination();
                playerRef.current = player;
                const synth = new sdk.SpeechSynthesizer(cfg, sdk.AudioConfig.fromSpeakerOutput(player));
                synthRef.current = synth;

                const startedAt = { t: null };
                let lastId = -1;

                // Sample the viseme list against real playback time, every frame.
                const tick = () => {
                    // Self-terminating: without this a tick belonging to a finished utterance keeps
                    // rescheduling forever, holding visemeRafRef non-null, and the NEXT utterance
                    // then refuses to start its own clock.
                    if (gen !== speakGenRef.current) {
                        visemeRafRef.current = null;
                        return;
                    }
                    const el = player.internalAudio;           // HTMLAudioElement owned by the SDK
                    // Before playback begins the SDK has not created its <audio> yet. Treat that as
                    // "not playing" (mouth closed) rather than "playing", now that the clock can
                    // start ahead of the audio.
                    const playing = el ? !el.paused && !el.ended : startedAt.t !== null;
                    const ms = el
                        ? el.currentTime * 1000
                        : startedAt.t === null
                            ? 0
                            : performance.now() - startedAt.t;

                    // Paused or stalled → close the mouth instead of carrying on.
                    let id = 0;
                    if (playing) {
                        const list = visemeListRef.current;
                        for (let i = list.length - 1; i >= 0; i -= 1) {
                            if (list[i].offsetMs <= ms) {
                                id = list[i].id;
                                break;
                            }
                        }
                    }
                    if (id !== lastId) {
                        lastId = id;
                        onVisemeRef.current?.(id, ms);
                    }
                    visemeRafRef.current = requestAnimationFrame(tick);
                };

                // The clock is started HERE, not only from onAudioStart. The SDK does not reliably
                // fire onAudioStart for every utterance once its audio context has been reused — the
                // second reply onwards played fine but with a dead mouth, because the clock that
                // drives the visemes was never started again. tick() already handles "audio has not
                // begun yet" (it reads el.paused), so starting early is safe.
                const startVisemeClock = () => {
                    if (visemeRafRef.current === null) visemeRafRef.current = requestAnimationFrame(tick);
                };
                player.onAudioStart = () => {
                    startedAt.t = performance.now();
                    setSpeaking(true);
                    startVisemeClock();
                };
                player.onAudioEnd = () => {
                    stopVisemeClock();
                    setSpeaking(false);
                    onVisemeRef.current?.(0, 0);
                    playerRef.current = null;
                    // Next queued sentence, if a streamed reply is still arriving.
                    const next = queueRef.current.shift();
                    if (next) {
                        playingRef.current = true;
                        speakOneRef.current?.(next);
                    } else {
                        playingRef.current = false;
                        onSpeechEndRef.current?.();
                    }
                };

                // audioOffset is in 100-nanosecond ticks. Keep the list sorted by offset.
                synth.visemeReceived = (_s, e) => {
                    visemeListRef.current.push({ id: e.visemeId, offsetMs: e.audioOffset / 10000 });
                    visemeListRef.current.sort((a, b) => a.offsetMs - b.offsetMs);
                };

                const ssml = buildSsml(clean, voice, style, rate, pitch);
                startVisemeClock();
                synth.speakSsmlAsync(
                    ssml,
                    (result) => {
                        if (gen !== speakGenRef.current) return;
                        if (result.reason !== sdk.ResultReason.SynthesizingAudioCompleted) {
                            setError(result.errorDetails || "Falha na síntese de voz.");
                            setSpeaking(false);
                        }
                        synth.close();
                        if (synthRef.current === synth) synthRef.current = null;
                    },
                    (err) => {
                        // Benign when we cancelled mid-handshake (barge-in, new turn): the socket
                        // was never ready, and surfacing it would put a red line under her face.
                        const benign = /websocket not ready|is closed|aborted/i.test(String(err));
                        if (gen === speakGenRef.current && !benign) setError(String(err));
                        setSpeaking(false);
                        synth.close();
                        if (synthRef.current === synth) synthRef.current = null;
                    }
                );
            } catch (e) {
                setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
                setSpeaking(false);
            }
        },
        [makeConfig]
    );

    const speakOneRef = useRef(null);
    speakOneRef.current = speakOne;

    /** Speak a complete answer now, replacing anything queued or playing. */
    const speak = useCallback(
        (text) => {
            cancelSpeech();
            playingRef.current = true;
            return speakOne(text);
        },
        [cancelSpeech, speakOne]
    );

    /**
     * Enqueue one chunk of a streamed reply. The first chunk starts immediately, the rest follow
     * seamlessly — this is what removes the long silence while the whole answer is generated.
     */
    const speakNext = useCallback(
        (text) => {
            const clean = String(text ?? "").trim();
            if (!clean) return;
            if (playingRef.current) queueRef.current.push(clean);
            else {
                playingRef.current = true;
                speakOne(clean);
            }
        },
        [speakOne]
    );

    // Unmount: release mic and speaker.
    useEffect(
        () => () => {
            stopListening();
            cancelSpeech();
        },
        [stopListening, cancelSpeech]
    );

    return {
        sttSupported: true,
        ttsSupported: true,
        listening,
        speaking,
        error,
        startListening,
        stopListening,
        toggleListening,
        speak,
        speakNext,
        cancelSpeech,
    };
}
