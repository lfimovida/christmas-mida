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

// The voice list is often empty on the first getVoices() call (Chrome loads it
// async and fires `voiceschanged` once ready). Cache it here and refresh on the
// event so the very first reply already gets the Portuguese voice.
let cachedVoices = [];
function refreshVoices() {
    if (ttsSupported) cachedVoices = window.speechSynthesis.getVoices() || [];
}
if (ttsSupported) {
    refreshVoices();
    window.speechSynthesis.addEventListener?.("voiceschanged", refreshVoices);
}

// Replies come back as markdown (tables, links, **bold**, `code`). Speaking the
// raw source reads the symbols aloud ("asterisco", "barra barra…", whole URLs),
// so flatten it to plain prose before handing it to the synthesiser.
function stripMarkdownForSpeech(md) {
    return String(md ?? "")
        // fenced code blocks → drop entirely
        .replace(/```[\s\S]*?```/g, " ")
        // images ![alt](url) → keep nothing (alt is rarely useful spoken)
        .replace(/!\[[^\]]*\]\([^)]*\)/g, " ")
        // links [text](url) → text
        .replace(/\[([^\]]+)\]\([^)]*\)/g, "$1")
        // inline code `code` → code
        .replace(/`([^`]*)`/g, "$1")
        // table separator rows (| --- | :--: |) → drop the line
        .replace(/^\s*\|?[\s:|-]+\|[\s:|-]*$/gm, " ")
        // remaining table pipes → sentence breaks so columns don't run together
        .replace(/\|/g, ", ")
        // headings, blockquotes and list bullets at line start
        .replace(/^\s{0,3}(#{1,6}|>|[-*+])\s+/gm, "")
        // ordered list markers "1. "
        .replace(/^\s{0,3}\d+\.\s+/gm, "")
        // emphasis / strikethrough markers
        .replace(/[*_~]/g, "")
        // emoji and other pictographs: neural voices read them out by name
        // ("cara sorridente"), which nobody wants. Also drop the joiners and
        // variation selectors that travel with them, keycap markers and flags.
        .replace(/[\p{Extended_Pictographic}\p{Emoji_Modifier}\p{Regional_Indicator}\u{FE0F}\u{200D}\u{20E3}]/gu, " ")
        // collapse whitespace
        .replace(/\s+/g, " ")
        .trim();
}

/**
 * @param {{ onTranscript?: (text: string) => void }} opts
 *   onTranscript fires once a final dictation result is recognised.
 */
export function useMidaVoice({ onTranscript } = {}) {
    const [listening, setListening] = useState(false);
    // True while a TTS utterance is actually being spoken (between the
    // browser's onstart and onend/onerror/cancel), so callers can drive the
    // avatar's "speaking" state without polling speechSynthesis themselves.
    const [speaking, setSpeaking] = useState(false);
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
        setSpeaking(false);
    }, []);

    const speak = useCallback((text) => {
        if (!ttsSupported) return;
        const clean = stripMarkdownForSpeech(text);
        if (!clean) return;

        const synth = window.speechSynthesis;
        synth.cancel();
        const utterance = new SpeechSynthesisUtterance(clean);
        utterance.lang = VOICE_LANG;
        utterance.onstart = () => setSpeaking(true);
        utterance.onend = () => setSpeaking(false);
        utterance.onerror = () => setSpeaking(false);
        // Prefer an installed Portuguese voice when one exists (pt-PT first, then
        // any pt-*). Voices are cached and refreshed on `voiceschanged`.
        const voices = cachedVoices.length ? cachedVoices : (refreshVoices(), cachedVoices);
        const ptVoice =
            voices.find((v) => v.lang?.toLowerCase() === "pt-pt") ||
            voices.find((v) => v.lang?.toLowerCase().startsWith("pt"));
        if (ptVoice) utterance.voice = ptVoice;
        // Chrome can swallow an utterance queued in the same tick as cancel();
        // deferring the speak() to the next frame sidesteps that race.
        const start = () => synth.speak(utterance);
        if (typeof requestAnimationFrame === "function") requestAnimationFrame(start);
        else start();
    }, []);

    return {
        sttSupported: !!SpeechRecognitionCtor,
        ttsSupported,
        listening,
        speaking,
        startListening,
        stopListening,
        toggleListening,
        speak,
        cancelSpeech,
    };
}
