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
export function useMidaAzureVoice({ onTranscript, onViseme, onSpeechEnd } = {}) {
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
    const synthRef = useRef(null);
    const playerRef = useRef(null);
    // Azure delivers every viseme up-front with an audio offset, long before the
    // corresponding audio plays. Firing them on setTimeout drifts against the real
    // playback clock and, worse, keeps firing while playback stalls — the mouth kept
    // moving during pauses. Instead we keep the list and sample it each frame against
    // the <audio> element's own currentTime, which stops when the audio stops.
    const visemeListRef = useRef([]);
    const visemeRafRef = useRef(null);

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
        stopVisemeClock();
        try {
            playerRef.current?.pause();
            playerRef.current?.close?.();
        } catch {
            /* already closed */
        }
        playerRef.current = null;
        try {
            synthRef.current?.close();
        } catch {
            /* already closed */
        }
        synthRef.current = null;
        setSpeaking(false);
        onVisemeRef.current?.(0, 0);
    }, []);

    const stopListening = useCallback(() => {
        const r = recognizerRef.current;
        if (r) {
            try {
                r.stopContinuousRecognitionAsync(
                    () => r.close(),
                    () => r.close()
                );
            } catch {
                /* not running */
            }
            recognizerRef.current = null;
        }
        setListening(false);
    }, []);

    // One utterance: recognise until the first final result (or silence), then stop.
    const startListening = useCallback(async () => {
        if (recognizerRef.current) return;
        cancelSpeech(); // Mida's voice must not bleed into the mic
        setError(null);
        try {
            const { sdk, cfg } = await makeConfig();
            const audio = sdk.AudioConfig.fromDefaultMicrophoneInput();
            const recognizer = new sdk.SpeechRecognizer(cfg, audio);
            recognizerRef.current = recognizer;
            setListening(true);

            recognizer.recognized = (_s, e) => {
                if (e.result?.reason === sdk.ResultReason.RecognizedSpeech) {
                    const text = (e.result.text || "").trim();
                    stopListening();
                    if (text) onTranscriptRef.current?.(text);
                }
            };
            recognizer.canceled = (_s, e) => {
                if (e.reason === sdk.CancellationReason.Error) {
                    setError(e.errorDetails || "Erro no reconhecimento de voz.");
                }
                stopListening();
            };
            recognizer.sessionStopped = () => stopListening();
            recognizer.startContinuousRecognitionAsync(undefined, (err) => {
                setError(String(err));
                stopListening();
            });
        } catch (e) {
            setError(e?.response?.data?.message || e?.message || "Voz indisponível.");
            setListening(false);
            recognizerRef.current = null;
        }
    }, [makeConfig, cancelSpeech, stopListening]);

    const toggleListening = useCallback(() => {
        if (recognizerRef.current) stopListening();
        else startListening();
    }, [startListening, stopListening]);

    const speak = useCallback(
        async (text) => {
            const clean = stripMarkdownForSpeech(text);
            if (!clean) return;
            cancelSpeech();
            setError(null);
            try {
                const { sdk, cfg, voice, style, rate, pitch } = await makeConfig();
                const player = new sdk.SpeakerAudioDestination();
                playerRef.current = player;
                const synth = new sdk.SpeechSynthesizer(cfg, sdk.AudioConfig.fromSpeakerOutput(player));
                synthRef.current = synth;

                const startedAt = { t: null };
                let lastId = -1;

                // Sample the viseme list against real playback time, every frame.
                const tick = () => {
                    const el = player.internalAudio;           // HTMLAudioElement owned by the SDK
                    const playing = el ? !el.paused && !el.ended : true;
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

                player.onAudioStart = () => {
                    startedAt.t = performance.now();
                    setSpeaking(true);
                    if (visemeRafRef.current === null) visemeRafRef.current = requestAnimationFrame(tick);
                };
                player.onAudioEnd = () => {
                    stopVisemeClock();
                    setSpeaking(false);
                    onVisemeRef.current?.(0, 0);
                    playerRef.current = null;
                    onSpeechEndRef.current?.();
                };

                // audioOffset is in 100-nanosecond ticks. Keep the list sorted by offset.
                synth.visemeReceived = (_s, e) => {
                    visemeListRef.current.push({ id: e.visemeId, offsetMs: e.audioOffset / 10000 });
                    visemeListRef.current.sort((a, b) => a.offsetMs - b.offsetMs);
                };

                const ssml = buildSsml(clean, voice, style, rate, pitch);
                synth.speakSsmlAsync(
                    ssml,
                    (result) => {
                        if (result.reason !== sdk.ResultReason.SynthesizingAudioCompleted) {
                            setError(result.errorDetails || "Falha na síntese de voz.");
                            setSpeaking(false);
                        }
                        synth.close();
                        if (synthRef.current === synth) synthRef.current = null;
                    },
                    (err) => {
                        setError(String(err));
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
        [makeConfig, cancelSpeech]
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
        cancelSpeech,
    };
}
