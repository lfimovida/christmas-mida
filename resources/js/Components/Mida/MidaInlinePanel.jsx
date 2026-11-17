import { useCallback, useEffect, useRef, useState } from "react";
import { FaRobot } from "react-icons/fa";
import { IoSend } from "react-icons/io5";
import { usePage } from "@inertiajs/react";
import { apiUrl } from "@/Utils/apiUrl";
import MidaMessage from "./MidaMessage";
import { lastShownAnswerId } from "./confirmation.js";
import MidaAvatar from "./Avatar/MidaAvatar";

/**
 * Mida embutida (inline) — versão em painel do chat da Mida para a Área do
 * Formando (separador "Mida" ao lado do "Conteúdo da Formação").
 *
 * Reutiliza exatamente o mesmo backend do widget flutuante
 * (/web-api/mida/conversations); não é uma integração de IA nova. O `context`
 * (formação + vídeo atual) é prefixado apenas à PRIMEIRA mensagem enviada para
 * a Mida saber onde o formando está — no ecrã só aparece o texto do formando.
 */
export default function MidaInlinePanel({ context = null, academyOpen = false }) {
    // Mesma porta que o widget flutuante (midaEnabled) e a mesma capacidade de
    // avatar (midaAvatar): quem não tem o 3D vê o retrato estático. Na Área do
    // Formando, `academyOpen` (LF-1511, MidaAccess::academyForUser) abre o
    // painel ao formando mesmo sem o Trainee em «Quem vê a Mida»; a API da
    // conversa aceita-o pela mesma regra (MidaAccess::chatForUser).
    const { midaEnabled, midaAvatar, midaVisualAssets } = usePage().props;
    const [conversationId, setConversationId] = useState(null);
    const [messages, setMessages] = useState([]);
    const [input, setInput] = useState("");
    const [loading, setLoading] = useState(false);
    const sentContextRef = useRef(false);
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

    const send = useCallback(async () => {
        const text = input.trim();
        if (!text || loading) return;

        setInput("");
        setMessages((m) => [...m, { id: `u-${Date.now()}`, role: "user", content: text }]);
        setLoading(true);

        // Contexto da formação só na primeira mensagem da conversa.
        let payload = text;
        if (context && !sentContextRef.current) {
            payload = `[Contexto: o formando está na Academia L&F — ${context}] ${text}`;
            sentContextRef.current = true;
        }

        try {
            const id = await ensureConversation();
            const res = await window.axios.post(
                apiUrl(`/web-api/mida/conversations/${id}/messages`),
                { message: payload, shown_message_id: lastShownAnswerId(messages) }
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
    }, [input, loading, context, ensureConversation, messages]);

    if (!midaEnabled && !academyOpen) {
        return (
            <div className="flex flex-col items-center justify-center text-center text-sm text-neutral-500 py-12 px-6">
                <FaRobot className="h-10 w-10 mb-3 text-neutral-300" />
                A Mida não está disponível de momento.
            </div>
        );
    }

    return (
        <div className="flex flex-col h-96">
            <div
                className="rounded-t-2xl"
                style={{ background: "linear-gradient(135deg, #e2a90c 0%, #f3c552 100%)" }}
            >
                <MidaAvatar state={loading ? "thinking" : "idle"} height={140} static={!midaAvatar} assetUrls={midaVisualAssets} />
            </div>
            <div ref={scrollRef} className="flex-1 overflow-y-auto p-3 space-y-3 bg-secondary-light">
                {messages.length === 0 && (
                    <div className="text-center text-sm text-neutral-500 mt-8 px-4">
                        <FaRobot className="h-8 w-8 mx-auto mb-2 text-neutral-400" />
                        Olá! Sou a <strong>Mida</strong>. Tira aqui as tuas dúvidas
                        sobre a formação.
                    </div>
                )}

                {messages.map((m) => (
                    <MidaMessage key={m.id} role={m.role} content={m.content} />
                ))}

                {loading && (
                    <div className="flex justify-start">
                        <div className="bg-white border border-neutral-200 rounded-2xl rounded-bl-lg px-3 py-2 shadow-sm">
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
                className="border-t p-2 flex items-end gap-2 bg-white rounded-b-2xl"
            >
                <textarea
                    data-lf-draft
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === "Enter" && !e.shiftKey) {
                            e.preventDefault();
                            send();
                        }
                    }}
                    rows={1}
                    placeholder="Escreve a tua mensagem…"
                    className="flex-1 resize-none max-h-24 rounded-lg border border-neutral-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                />
                <button
                    type="submit"
                    disabled={loading || !input.trim()}
                    aria-label="Enviar"
                    className="flex items-center justify-center h-9 w-9 rounded-lg bg-neutral-900 text-white hover:bg-primary disabled:opacity-40 transition-colors"
                >
                    <IoSend className="h-4 w-4" />
                </button>
            </form>
        </div>
    );
}
