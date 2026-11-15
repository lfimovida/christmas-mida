// LF-100389 (fase 1) — conversa WhatsApp da equipa (Seguros na apólice,
// Imobiliário no processo). Igual em aspeto à «Conversa WhatsApp» do processo
// de crédito (LF-1477): bolhas do cliente à esquerda e da equipa à direita,
// recolhe acima de 10 mensagens, selo de recebidas por ver.
//
// FASE 1 NÃO ENVIA NADA: cada mensagem diz «Simulação — não enviado» e o
// cabeçalho avisa. «Simular mensagem do cliente» só vem do servidor fora de
// produção (can_simulate_inbound).
import { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaWhatsapp } from "react-icons/fa";
import { loadCollapsed, saveCollapsed, unseenInbound } from "@/lib/whatsappPanel";

export default function TeamWhatsAppPanel({ panel, userId, className = "mb-6" }) {
    const messages = panel?.messages ?? [];
    const storage = typeof window !== "undefined" ? window.localStorage : null;
    const [collapsed, setCollapsed] = useState(() => loadCollapsed(storage, `team-${userId}`, messages.length));
    const [body, setBody] = useState("");
    const [inbound, setInbound] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const seen = useRef(new Set(messages.map((m) => m.id)));
    const unseen = useMemo(() => (collapsed ? unseenInbound(messages, seen.current) : 0), [collapsed, messages]);

    useEffect(() => {
        if (!collapsed) messages.forEach((m) => seen.current.add(m.id));
    }, [collapsed, messages]);

    if (!panel) return null;

    const toggle = () => {
        const next = !collapsed;
        setCollapsed(next);
        saveCollapsed(storage, `team-${userId}`, next);
    };

    const post = (url, text, reset) => {
        if (!text.trim() || busy) return;
        setBusy(true);
        setError(null);
        router.post(url, { body: text }, {
            preserveScroll: true,
            only: ["teamWhatsApp", "flash", "errors"],
            onSuccess: () => reset(""),
            onError: (errs) => setError(errs.body || Object.values(errs)[0] || "Não foi possível registar a mensagem."),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className={`bg-white rounded-2xl shadow-sm p-4 sm:p-6 ${className}`} data-testid="team-whatsapp-panel" aria-label={`WhatsApp ${panel.team_label}`}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-emerald-50 px-3 py-2">
                <div className="min-w-0">
                    <p className="flex flex-wrap items-center gap-x-2 text-sm font-bold text-emerald-800">
                        <FaWhatsapp aria-hidden="true" />
                        <span>WhatsApp {panel.team_label}</span>
                        {unseen > 0 && (
                            <span className="rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-bold text-white" data-testid="team-whatsapp-unseen">
                                {unseen} {unseen === 1 ? "nova" : "novas"}
                            </span>
                        )}
                    </p>
                    <p className="text-xs text-emerald-700" data-testid="team-whatsapp-team-phone">
                        Número da equipa: {panel.team_phone || "por definir"}
                        {/* The «Ativo» switch in Email Settings: shown, never blocking (phase 1 sends nothing). */}
                        {panel.team_phone && !panel.team_active && <span className="font-bold"> · inativo</span>}
                    </p>
                    <p className="text-xs text-emerald-800">
                        {panel.client_role}: <strong>{panel.client_name}</strong>
                        {" · "}<span className="whitespace-nowrap">{panel.client_phone || "sem número de telemóvel válido"}</span>
                    </p>
                </div>
                <button type="button" onClick={toggle} className="min-h-[36px] rounded-full px-3 text-xs font-bold text-emerald-800 hover:bg-emerald-100" aria-expanded={!collapsed}>
                    {collapsed ? `Mostrar conversa (${messages.length})` : "Recolher"}
                </button>
            </div>

            {panel.simulation && (
                <p className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="team-whatsapp-simulation-note">
                    <strong>Modo de simulação.</strong> Nada é enviado ao cliente: as mensagens ficam registadas como «Simulação — não enviado».
                </p>
            )}

            <p className={`mb-3 text-xs ${panel.consent?.ok ? "text-emerald-700" : "text-neutral-600"}`}>{panel.consent?.label}</p>
            {!panel.phone_usable && (
                <p className="mb-3 text-xs text-neutral-600" data-testid="team-whatsapp-no-phone">
                    Sem número de telemóvel válido registado: com o envio real ligado não seria possível escrever a este cliente.
                </p>
            )}

            {!collapsed && (
                <div className="mb-3 max-h-[28rem] space-y-2 overflow-y-auto rounded-2xl bg-neutral-50 p-3" data-testid="team-whatsapp-messages">
                    {messages.length === 0 && (
                        <p className="py-4 text-center text-sm text-neutral-500">Ainda não há mensagens nesta conversa.</p>
                    )}
                    {messages.map((m) => {
                        const out = m.direction === "outbound";
                        return (
                            <div key={m.id} className={`flex ${out ? "justify-end" : "justify-start"}`}>
                                <div className={`max-w-[85%] rounded-2xl border px-3 py-2 ${out ? "border-emerald-200 bg-emerald-50" : "border-neutral-200 bg-white"}`} data-direction={m.direction}>
                                    <p className="text-[11px] font-bold text-neutral-600">{m.author}</p>
                                    <p className="whitespace-pre-wrap break-words text-sm text-neutral-900">{m.body}</p>
                                    <p className="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-neutral-500">
                                        <span>{m.at_formatted}</span>
                                        <span className="rounded-full bg-amber-100 px-2 py-0.5 font-bold text-amber-900" data-testid="team-whatsapp-status">{m.status_label}</span>
                                    </p>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {panel.can_write ? (
                <form onSubmit={(e) => { e.preventDefault(); post(panel.routes.send, body, setBody); }} className="flex flex-col gap-2 sm:flex-row">
                    <label htmlFor={`team-wa-body-${panel.team}`} className="sr-only">Mensagem para o cliente</label>
                    <textarea
                        id={`team-wa-body-${panel.team}`}
                        value={body}
                        onChange={(e) => setBody(e.target.value)}
                        maxLength={panel.max_body}
                        rows={2}
                        placeholder="Escrever ao cliente (simulação — não é enviado)"
                        className="min-h-[44px] flex-1 rounded-lg border border-neutral-300 px-3 py-2 text-sm focus:border-emerald-500 focus:ring-emerald-500"
                    />
                    <button type="submit" disabled={busy || !body.trim()} className="min-h-[44px] rounded-full bg-emerald-600 px-5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">
                        {busy ? "A registar…" : "Enviar"}
                    </button>
                </form>
            ) : (
                <p className="text-xs text-neutral-500">
                    Pode ler a conversa, mas não escrever ao cliente.
                </p>
            )}

            {panel.can_simulate_inbound && (
                <details className="mt-3 mr-16 rounded-lg border border-dashed border-neutral-300 bg-neutral-50 px-3 py-2 sm:mr-0" data-testid="team-whatsapp-dev-inbound">
                    <summary className="cursor-pointer text-xs font-bold text-neutral-600">Simular mensagem do cliente (só DEV)</summary>
                    <form onSubmit={(e) => { e.preventDefault(); post(panel.routes.simulate_inbound, inbound, setInbound); }} className="mt-2 flex flex-col gap-2 sm:flex-row">
                        <label htmlFor={`team-wa-inbound-${panel.team}`} className="sr-only">Mensagem do cliente (simulada)</label>
                        <input
                            id={`team-wa-inbound-${panel.team}`}
                            value={inbound}
                            onChange={(e) => setInbound(e.target.value)}
                            maxLength={panel.max_body}
                            placeholder="O que o cliente responde"
                            className="min-h-[44px] flex-1 rounded-lg border border-neutral-300 px-3 py-2 text-sm"
                        />
                        <button type="submit" disabled={busy || !inbound.trim()} className="min-h-[44px] rounded-full border border-neutral-300 bg-white px-4 text-sm font-bold text-neutral-700 disabled:opacity-50">
                            Simular recebida
                        </button>
                    </form>
                </details>
            )}

            {error && <p role="alert" className="mt-2 text-sm text-danger">{error}</p>}
        </section>
    );
}

