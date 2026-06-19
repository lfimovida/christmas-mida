import { useCallback, useEffect, useRef, useState } from "react";

// Tier-1 voice support for Mida: browser-native Web Speech API only — no backend,
// no Azure spend. Speech-to-text uses SpeechRecognition (webkit-prefixed in
// Chrome/Edge); text-to-speech uses speechSynthesis. Both degrade gracefully:
// where the API is missing (Firefox STT, older browsers) the hook reports
// `*Supported: false` and the widget simply hides the corresponding control.
const SpeechRecognitionCtor =
    typeof window !== "undefined"
        ? window.SpeechRecognition || window.webkitSpeechRecognition
        : null;

const ttsSupported = typeof window !== "undefined" && "speechSynthesis" in window;

// Mida speaks European Portuguese; the language tag also steers TTS voice choice.
export const VOICE_LANG = "pt-PT";

/**
 * @param {{ onTranscript?: (text: string) => void }} opts
 *   onTranscript fires once a final dictation result is recognised.
 */
export function useMidaVoice({ onTranscript } = {}) {
    const [listening, setListening] = useState(false);
    const recognitionRef = useRef(null);
    // Keep the latest callback without rebuilding the recognition instance.
    const onTranscriptRef = useRef(onTranscript);
    onTranscriptRef.current = onTranscript;

    // Build the recognition instance once.
    useEffect(() => {
        if (!SpeechRecognitionCtor) return undefined;

        const recognition = new SpeechRecognitionCtor();
        recognition.lang = VOICE_LANG;
        recognition.interimResults = false;
        recognition.maxAlternatives = 1;
        recognition.continuous = false;

        recognition.onresult = (event) => {
            const transcript = Array.from(event.results)
                .map((r) => r[0]?.transcript ?? "")
                .join(" ")
                .trim();
            if (transcript) onTranscriptRef.current?.(transcript);
        };
        recognition.onend = () => setListening(false);
        recognition.onerror = () => setListening(false);

        recognitionRef.current = recognition;
        return () => {
            try {
                recognition.abort();
            } catch {
                /* already stopped */
            }
            recognitionRef.current = null;
        };
    }, []);

    const stopListening = useCallback(() => {
        const r = recognitionRef.current;
        if (r) {
            try {
                r.stop();
            } catch {
                /* not running */
            }
        }
        setListening(false);
    }, []);

    const startListening = useCallback(() => {
        const r = recognitionRef.current;
        if (!r || listening) return;
        // Don't let Mida's own voice bleed into the mic.
        if (ttsSupported) window.speechSynthesis.cancel();
        try {
            r.start();
            setListening(true);
        } catch {
            // start() throws if invoked while already active; ignore.
        }
    }, [listening]);

    const toggleListening = useCallback(() => {
        if (listening) stopListening();
        else startListening();
    }, [listening, startListening, stopListening]);

    const cancelSpeech = useCallback(() => {
        if (ttsSupported) window.speechSynthesis.cancel();
    }, []);

    const speak = useCallback((text) => {
        const clean = String(text ?? "").trim();
        if (!ttsSupported || !clean) return;

        window.speechSynthesis.cancel();
        const utterance = new SpeechSynthesisUtterance(clean);
        utterance.lang = VOICE_LANG;
        // Prefer an installed Portuguese voice when one exists; the list can be
        // empty until the browser fires `voiceschanged`, so this is best-effort.
        const ptVoice = window.speechSynthesis
            .getVoices()
            .find((v) => v.lang?.toLowerCase().startsWith("pt"));
        if (ptVoice) utterance.voice = ptVoice;
        window.speechSynthesis.speak(utterance);
    }, []);

    return {
        sttSupported: !!SpeechRecognitionCtor,
        ttsSupported,
        listening,
        startListening,
        stopListening,
        toggleListening,
        speak,
        cancelSpeech,
    };
}
