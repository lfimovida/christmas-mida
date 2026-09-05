import { useCallback, useEffect, useRef, useState } from "react";
import { apiUrl } from "@/Utils/apiUrl";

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

// Markdown → prose, same rules as the browser tier (kept local to avoid a
// circular import; the two hooks are alternatives, never both active).
function stripMarkdownForSpeech(md) {
    return String(md ?? "")
        .replace(/```[\s\S]*?```/g, " ")
        .replace(/!\[[^\]]*\]\([^)]*\)/g, " ")
        .replace(/\[([^\]]+)\]\([^)]*\)/g, "$1")
        .replace(/`([^`]*)`/g, "$1")
        .replace(/^\s*\|?[\s:|-]+\|[\s:|-]*$/gm, " ")
        .replace(/\|/g, ", ")
        .replace(/^\s{0,3}(#{1,6}|>|[-*+])\s+/gm, "")
        .replace(/^\s{0,3}\d+\.\s+/gm, "")
        .replace(/[*_~]/g, "")
        // emoji and other pictographs: neural voices read them out by name
        // ("cara sorridente"), which nobody wants. Also drop the joiners and
        // variation selectors that travel with them, keycap markers and flags.
        .replace(/[\p{Extended_Pictographic}\p{Emoji_Modifier}\p{Regional_Indicator}\u{FE0F}\u{200D}\u{20E3}]/gu, " ")
        .replace(/\s+/g, " ")
        .trim();
}

const escapeXml = (s) =>
    s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");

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
    // Viseme events arrive ahead of playback with an audio offset; we schedule
    // them against the player's clock so the mouth matches the sound.
    const visemeTimersRef = useRef([]);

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
        return { sdk, cfg, voice: t.voice };
    }, [getToken]);

    const clearVisemeTimers = () => {
        visemeTimersRef.current.forEach((id) => clearTimeout(id));
        visemeTimersRef.current = [];
    };

    const cancelSpeech = useCallback(() => {
        clearVisemeTimers();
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
                const { sdk, cfg, voice } = await makeConfig();
                const player = new sdk.SpeakerAudioDestination();
                playerRef.current = player;
                const synth = new sdk.SpeechSynthesizer(cfg, sdk.AudioConfig.fromSpeakerOutput(player));
                synthRef.current = synth;

                const startedAt = { t: null };
                player.onAudioStart = () => {
                    startedAt.t = performance.now();
                    setSpeaking(true);
                    // Flush visemes that were queued before playback started.
                    pending.forEach(schedule);
                    pending.length = 0;
                };
                player.onAudioEnd = () => {
                    clearVisemeTimers();
                    setSpeaking(false);
                    onVisemeRef.current?.(0, 0);
                    playerRef.current = null;
                    onSpeechEndRef.current?.();
                };

                const pending = [];
                const schedule = ({ id, offsetMs }) => {
                    const delay = Math.max(0, offsetMs - (performance.now() - startedAt.t));
                    visemeTimersRef.current.push(
                        setTimeout(() => onVisemeRef.current?.(id, offsetMs), delay)
                    );
                };
                // audioOffset is in 100-nanosecond ticks.
                synth.visemeReceived = (_s, e) => {
                    const ev = { id: e.visemeId, offsetMs: e.audioOffset / 10000 };
                    if (startedAt.t === null) pending.push(ev);
                    else schedule(ev);
                };

                const ssml =
                    `<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="${AZURE_LANG}">` +
                    `<voice name="${voice}"><prosody rate="+4%">${escapeXml(clean)}</prosody></voice></speak>`;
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
