import { useCallback, useEffect, useRef, useState } from "react";
import { FaMicrophone, FaMicrophoneSlash, FaVolumeUp, FaVolumeMute, FaHeadset } from "react-icons/fa";
import { IoSend } from "react-icons/io5";
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from "@/Components/ui/sheet";
import { apiUrl } from "@/Utils/apiUrl";
import MidaMessage from "./MidaMessage";
import { useMidaVoice } from "./useMidaVoice";
import { useMidaAzureVoice } from "./useMidaAzureVoice";
import MidaAvatar from "./Avatar/MidaAvatar";

/**
 * Mida — floating AI-agent widget. Mounted once at the app root so it appears
 * on every page regardless of layout. `enabled` comes from the initial Inertia
 * page props (midaEnabled = MIDA_ENABLED for a logged-in user) and only changes
 * on a full reload (login/logout). The former ?mode=god URL gate was removed
 * with the avatar release: when Mida is enabled she is visible to everyone.
 * Talks to /web-api/mida via the pre-configured axios instance (session auth + CSRF).
 */
/**
 * `speech` (midaSpeech page prop): the backend has an Azure Speech key, so voice
 * uses the neural pt-PT tier with real lip-sync instead of the browser APIs.
 * Fixed for the lifetime of the page (it only changes on a full reload).
 */
export default function MidaWidget({ enabled = false, speech = false }) {
    const avatarRef = useRef(null);
    // Hands-free conversation: replies are spoken and the mic re-opens after
    // Mida finishes talking. Off by default; the headset button toggles it.
    const [conversation, setConversation] = useState(false);
    const conversationRef = useRef(false);
    // Remember whether the last message was dictated so the reply is spoken
    // even when the read-aloud toggle is off (you talk → she talks).
    const lastInputVoiceRef = useRef(false);
    const [open, setOpen] = useState(false);
    const [conversationId, setConversationId] = useState(null);
    const [messages, setMessages] = useState([]);
    const [input, setInput] = useState("");
    const [loading, setLoading] = useState(false);
    // When on, Mida reads each reply aloud (Tier-1 browser TTS).
    const [speakReplies, setSpeakReplies] = useState(false);
    const speakRepliesRef = useRef(false);
    const scrollRef = useRef(null);

    useEffect(() => {
        const el = scrollRef.current;
        if (el) el.scrollTop = el.scrollHeight;
    }, [messages, loading]);

    const ensureConversation = useCallback(async () => {
        if (conversationId) return conversationId;
        const res = await window.axios.post(apiUrl("/web-api/mida/conversations"));
        const id = res.data.conversation.id;
        setConversationId(id);
        return id;
    }, [conversationId]);

    // `dictated` lets voice input bypass the `input` state (which would be stale
    // in this closure); typed sends call send() with no argument.
    const send = useCallback(async (dictated) => {
        const text = (typeof dictated === "string" ? dictated : input).trim();
        if (!text || loading) return;

        setInput("");
        setMessages((m) => [...m, { id: `u-${Date.now()}`, role: "user", content: text }]);
        setLoading(true);

        try {
            const id = await ensureConversation();
            const res = await window.axios.post(
                apiUrl(`/web-api/mida/conversations/${id}/messages`),
                { message: text }
            );
            setMessages((m) => [...m, res.data.message]);
        } catch (e) {
            const msg =
                e.response?.data?.message ||
                "Ocorreu um erro ao contactar a Mida. Tente novamente.";
            setMessages((m) => [
                ...m,
                { id: `e-${Date.now()}`, role: "assistant", content: `⚠️ ${msg}` },
            ]);
        } finally {
            setLoading(false);
        }
    }, [input, loading, ensureConversation]);

    // Voice (Tier 1, browser-native). Dictation feeds straight into send();
    // controls below are only rendered where the browser supports each API.
    // Both tiers are instantiated (hooks must be unconditional); only the
    // selected one is wired to the UI. The browser tier is inert when unused.
    const onTranscript = (text) => {
        lastInputVoiceRef.current = true;
        send(text);
    };
    const browserVoice = useMidaVoice({ onTranscript });
    const azureVoice = useMidaAzureVoice({
        onTranscript,
        onViseme: (id) => avatarRef.current?.applyViseme?.(id),
        onSpeechEnd: () => {
            if (conversationRef.current && open) startListeningRef.current?.();
        },
    });
    const voice = speech ? azureVoice : browserVoice;
    const { sttSupported, ttsSupported, listening, speaking, toggleListening, stopListening, speak, cancelSpeech } = voice;
    const startListeningRef = useRef(null);
    startListeningRef.current = voice.startListening;

    // Drives the 3D avatar's pose/expression. Precedence: a reply being
    // generated beats dictation, which beats a reply being read aloud.
    // Greeting nod for ~1.6 s whenever the panel opens (the GLB ships a one-shot "greet" clip;
    // without clips the state simply falls back to idle motion).
    const [greeting, setGreeting] = useState(false);
    useEffect(() => {
        if (!open) return undefined;
        setGreeting(true);
        const id = setTimeout(() => setGreeting(false), 1700);
        return () => clearTimeout(id);
    }, [open]);
    const avatarState = loading ? "thinking" : listening ? "listening" : speaking ? "speaking" : greeting ? "greet" : "idle";

    // Speak each new assistant reply aloud while the toggle is on (skip our own
    // ⚠️ error bubbles). Read from a ref so toggling doesn't re-fire on old messages.
    useEffect(() => {
        speakRepliesRef.current = speakReplies;
        if (!speakReplies && !conversationRef.current) cancelSpeech();
    }, [speakReplies, cancelSpeech]);

    useEffect(() => {
        conversationRef.current = conversation;
        if (conversation) {
            // Entering hands-free mode: start by listening.
            voice.startListening?.();
        } else {
            stopListening();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [conversation]);

    useEffect(() => {
        const wantSpoken = speakRepliesRef.current || conversationRef.current || lastInputVoiceRef.current;
        lastInputVoiceRef.current = false;
        if (!wantSpoken) return;
        const last = messages[messages.length - 1];
        if (last?.role === "assistant" && !String(last.content).startsWith("⚠️")) {
            speak(last.content);
        }
    }, [messages, speak]);

    // Leaving the conversation shouldn't leave the mic hot or a reply talking.
    useEffect(() => {
        if (!open) {
            stopListening();
            cancelSpeech();
            setConversation(false);
        }
    }, [open, stopListening, cancelSpeech]);

    const newConversation = () => {
        setConversationId(null);
        setMessages([]);
        stopListening();
        cancelSpeech();
    };

    const onKeyDown = (e) => {
        if (e.key === "Enter" && !e.shiftKey) {
            e.preventDefault();
            send();
        }
    };

    if (!enabled) return null;

    return (
        <>
            {!open && (
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Abrir assistente Mida"
                    className="fixed bottom-5 right-5 z-40 flex items-center justify-center h-14 w-14 rounded-full bg-white shadow-lg ring-2 ring-accent hover:ring-[3px] overflow-hidden transition-all focus:outline-none focus:ring-4 focus:ring-accent"
                >
                    <img
                        src="/mida/avatar/mida-fab.png"
                        alt=""
                        className="h-full w-full object-cover object-top rounded-full"
                        draggable={false}
                    />
                </button>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="right"
                    className="w-full sm:max-w-md p-0 flex flex-col gap-0"
                >
                    <SheetHeader className="p-0 gap-0 border-b text-left">
                        <div
                            className="relative px-4 pt-3 pb-2"
                            style={{ background: "linear-gradient(135deg, #e2a90c 0%, #f3c552 100%)" }}
                        >
                            <SheetTitle className="text-neutral-900 flex items-center justify-between gap-2 relative z-10">
                                <span className="text-base font-semibold drop-shadow-sm">Mida</span>
                                <span className="flex items-center gap-1">
                                {sttSupported && (
                                    <button
                                        type="button"
                                        onClick={() => setConversation((v) => !v)}
                                        aria-pressed={conversation}
                                        aria-label={conversation ? "Sair do modo conversa" : "Modo conversa (mãos livres)"}
                                        title={conversation ? "Modo conversa ativo — a Mida ouve e responde por voz" : "Modo conversa: fala, ela responde"}
                                        className={`flex items-center justify-center h-8 w-8 rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50 ${
                                            conversation
                                                ? "bg-neutral-900 text-accent"
                                                : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                        }`}
                                    >
                                        <FaHeadset className="h-4 w-4" />
                                    </button>
                                )}
                                {ttsSupported && (
                                    // mr-7 keeps this clear of the Sheet's own close (X)
                                    // button, which is absolutely positioned at right-4
                                    // top-4 — without it the X overlaps the toggle's right
                                    // half and real clicks land on close, dismissing Mida.
                                    <button
                                        type="button"
                                        onClick={() => setSpeakReplies((v) => !v)}
                                        aria-pressed={speakReplies}
                                        aria-label={speakReplies ? "Desativar leitura em voz alta" : "Ler respostas em voz alta"}
                                        title={speakReplies ? "Leitura em voz alta ativada" : "Ler respostas em voz alta"}
                                        className={`mr-7 flex items-center justify-center h-8 w-8 rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-neutral-900/50 ${
                                            speakReplies
                                                ? "bg-neutral-900 text-accent"
                                                : "text-neutral-900/70 hover:text-neutral-900 hover:bg-white/40"
                                        }`}
                                    >
                                        {speakReplies ? (
                                            <FaVolumeUp className="h-4 w-4" />
                                        ) : (
                                            <FaVolumeMute className="h-4 w-4" />
                                        )}
                                    </button>
                                )}
                                </span>
                            </SheetTitle>
                            <SheetDescription className="sr-only">
                                Assistente interna da LF Seguros. Escreva ou dite a sua
                                mensagem e a Mida responde.
                            </SheetDescription>

                            <MidaAvatar ref={avatarRef} state={avatarState} height={220} className="w-full" lipSync={speech} />
                            {voice.error && (
                                <p className="relative z-10 text-[11px] text-red-900/80 bg-white/60 rounded px-2 py-0.5 w-fit">
                                    {voice.error}
                                </p>
                            )}

                            <button
                                type="button"
                                onClick={newConversation}
                                className="relative z-10 text-xs font-medium text-neutral-900/80 hover:text-neutral-900 text-left w-fit"
                            >
                                + Nova conversa
                            </button>
                        </div>
                    </SheetHeader>

                    <div
                        ref={scrollRef}
                        className="flex-1 overflow-y-auto p-4 space-y-3 bg-secondary"
                    >
                        {messages.length === 0 && (
                            <div className="text-center text-sm text-neutral-500 mt-10 px-6">
                                Olá! Sou a <strong>Mida</strong>, a assistente interna da LF
                                Seguros. Posso consultar os seus processos, apólices e
                                notificações — e ajudar a tratá-los. Em que posso ajudar?
                            </div>
                        )}

                        {messages.map((m) => (
                            <MidaMessage key={m.id} role={m.role} content={m.content} />
                        ))}

                        {loading && (
                            <div className="flex justify-start">
                                <div className="bg-white border border-neutral-200 rounded-2xl rounded-bl-sm px-3 py-2 shadow-sm">
                                    <span className="flex gap-1">
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce [animation-delay:-0.3s]" />
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce [animation-delay:-0.15s]" />
                                        <span className="h-2 w-2 bg-neutral-400 rounded-full animate-bounce" />
                                    </span>
                                </div>
                            </div>
                        )}
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            send();
                        }}
                        className="border-t p-3 flex items-end gap-2 bg-white"
                    >
                        {sttSupported && (
                            <button
                                type="button"
                                onClick={toggleListening}
                                disabled={loading}
                                aria-pressed={listening}
                                aria-label={listening ? "Parar de ditar" : "Ditar mensagem"}
                                title={listening ? "A ouvir… clique para parar" : "Ditar mensagem"}
                                className={`flex items-center justify-center h-10 w-10 rounded-lg transition-colors disabled:opacity-40 ${
                                    listening
                                        ? "bg-red-600 text-white animate-pulse"
                                        : "bg-neutral-100 text-neutral-700 hover:bg-neutral-200"
                                }`}
                            >
                                {listening ? (
                                    <FaMicrophoneSlash className="h-4 w-4" />
                                ) : (
                                    <FaMicrophone className="h-4 w-4" />
                                )}
                            </button>
                        )}
                        <textarea
                            value={input}
                            onChange={(e) => setInput(e.target.value)}
                            onKeyDown={onKeyDown}
                            rows={1}
                            placeholder="Escreva a sua mensagem…"
                            className="flex-1 resize-none max-h-32 rounded-lg border border-neutral-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                        />
                        <button
                            type="submit"
                            disabled={loading || !input.trim()}
                            aria-label="Enviar"
                            className="flex items-center justify-center h-10 w-10 rounded-lg bg-neutral-900 text-white hover:bg-primary disabled:opacity-40 transition-colors"
                        >
                            <IoSend className="h-4 w-4" />
                        </button>
                    </form>
                </SheetContent>
            </Sheet>
        </>
    );
}
