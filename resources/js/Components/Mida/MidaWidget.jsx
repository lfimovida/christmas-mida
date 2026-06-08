import { useCallback, useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaRobot } from "react-icons/fa";
import { IoSend } from "react-icons/io5";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/Components/ui/sheet";
import { apiUrl } from "@/Utils/apiUrl";
import MidaMessage from "./MidaMessage";

// Mida lives behind "god mode": it only appears when the URL carries
// ?mode=god (mirrors TheCalendar's god-mode gate). This keeps the agent hidden
// during rollout/testing while still reachable to anyone who knows the param.
const isGodMode = () =>
    new URLSearchParams(window.location.search).get("mode") === "god";

/**
 * Mida — floating AI-agent widget. Mounted once at the app root so it appears
 * on every page regardless of layout. `enabled` comes from the initial Inertia
 * page props (midaEnabled), which is false for guests and only changes on a
 * full reload (login/logout). Visibility additionally requires god mode
 * (?mode=god), tracked reactively across Inertia navigations. Talks to
 * /web-api/mida via the pre-configured axios instance (session auth + CSRF).
 */
export default function MidaWidget({ enabled = false }) {
    const [god, setGod] = useState(isGodMode());
    const [open, setOpen] = useState(false);
    const [conversationId, setConversationId] = useState(null);
    const [messages, setMessages] = useState([]);
    const [input, setInput] = useState("");
    const [loading, setLoading] = useState(false);
    const scrollRef = useRef(null);

    useEffect(() => {
        const el = scrollRef.current;
        if (el) el.scrollTop = el.scrollHeight;
    }, [messages, loading]);

    // Re-evaluate god mode whenever the URL changes (Inertia visit or back/forward).
    useEffect(() => {
        const sync = () => {
            const on = isGodMode();
            setGod(on);
            if (!on) setOpen(false);
        };
        const off = router.on("navigate", sync);
        window.addEventListener("popstate", sync);
        return () => {
            off();
            window.removeEventListener("popstate", sync);
        };
    }, []);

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

    const newConversation = () => {
        setConversationId(null);
        setMessages([]);
    };

    const onKeyDown = (e) => {
        if (e.key === "Enter" && !e.shiftKey) {
            e.preventDefault();
            send();
        }
    };

    if (!enabled || !god) return null;

    return (
        <>
            {!open && (
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Abrir assistente Mida"
                    className="fixed bottom-5 right-5 z-40 flex items-center justify-center h-14 w-14 rounded-full bg-neutral-900 text-white shadow-lg hover:bg-primary transition-colors focus:outline-none focus:ring-2 focus:ring-accent"
                >
                    <FaRobot className="h-6 w-6" />
                </button>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="right"
                    className="w-full sm:max-w-md p-0 flex flex-col gap-0"
                >
                    <SheetHeader className="px-4 py-3 border-b bg-neutral-900 text-left">
                        <SheetTitle className="text-white flex items-center gap-2">
                            <FaRobot className="h-5 w-5 text-accent" /> Mida
                        </SheetTitle>
                        <button
                            type="button"
                            onClick={newConversation}
                            className="text-xs text-neutral-300 hover:text-white text-left w-fit"
                        >
                            + Nova conversa
                        </button>
                    </SheetHeader>

                    <div
                        ref={scrollRef}
                        className="flex-1 overflow-y-auto p-4 space-y-3 bg-secondary"
                    >
                        {messages.length === 0 && (
                            <div className="text-center text-sm text-neutral-500 mt-10 px-6">
                                <FaRobot className="h-10 w-10 mx-auto mb-3 text-neutral-400" />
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
