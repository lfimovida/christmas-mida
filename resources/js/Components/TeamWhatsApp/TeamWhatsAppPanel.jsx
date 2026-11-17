// LF-100389 (fase 1) — conversa WhatsApp da equipa (Seguros na apólice,
// Imobiliário no processo). Igual em aspeto à «Conversa WhatsApp» do processo
// de crédito (LF-1477): bolhas do cliente à esquerda e da equipa à direita,
// recolhe acima de 10 mensagens, selo de recebidas por ver.
//
// FASE 1 NÃO ENVIA NADA: cada mensagem diz «Simulação — não enviado» e o
// cabeçalho avisa. «Simular mensagem do cliente» só vem do servidor fora de
// produção (can_simulate_inbound).
//
// LF-1772 (fatia 1): o painel passa a ser «Comunicações» — uma linha do tempo
// (WhatsApp + emails que a plataforma regista para o registo), mais recente em
// cima, com filtro por canal; a janela de 24 h (aberta: texto livre; fechada:
// só modelo) e os modelos escritos a partir dos nossos emails. O servidor
// manda e confirma a regra da janela; aqui só se desenha.
import { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaWhatsapp } from "react-icons/fa";
import { defaultTemplateKey, loadCollapsed, saveCollapsed, unseenInbound } from "@/lib/whatsappPanel";

export default function TeamWhatsAppPanel({ panel, userId, className = "mb-6" }) {
    const messages = panel?.messages ?? [];
    const timeline = panel?.timeline ?? null;
    const templates = panel?.templates ?? [];
    const windowOpen = panel?.window?.open ?? true;
    const [channel, setChannel] = useState("all");
    const [template, setTemplate] = useState(() => defaultTemplateKey(windowOpen, templates));
    // #1240 validation: when the window opens (the client wrote) or closes while
    // the page is open, the choice follows it — free text when open, the first
    // template when closed — so the banner and the box never disagree.
    const [lastWindowOpen, setLastWindowOpen] = useState(windowOpen);
    if (lastWindowOpen !== windowOpen) {
        setLastWindowOpen(windowOpen);
        setTemplate(defaultTemplateKey(windowOpen, templates));
    }
    const storage = typeof window !== "undefined" ? window.localStorage : null;
    // #1240 validation: with «Comunicações» the count is every item (emails too).
    const itemCount = timeline ? timeline.length : messages.length;
    const [collapsed, setCollapsed] = useState(() => loadCollapsed(storage, `team-${userId}`, itemCount));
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

    const post = (url, text, reset, tpl = "") => {
        if ((!tpl && !text.trim()) || busy) return;
        setBusy(true);
        setError(null);
        router.post(url, tpl ? { template: tpl } : { body: text }, {
            preserveScroll: true,
            only: ["teamWhatsApp", "flash", "errors"],
            onSuccess: () => reset(""),
            onError: (errs) => setError(errs.body || errs.template || Object.values(errs)[0] || "Não foi possível registar a mensagem."),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className={`bg-white rounded-2xl shadow-sm p-4 sm:p-6 ${className}`} data-testid="team-whatsapp-panel" aria-label={`Comunicações ${panel.team_label}`}>
            {timeline && <h2 className="mb-3 text-lg font-bold text-neutral-900">Comunicações</h2>}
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
                    {collapsed ? `${timeline ? "Mostrar comunicações" : "Mostrar conversa"} (${itemCount})` : "Recolher"}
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

            {!collapsed && timeline && (
                <Timeline items={timeline} channel={channel} setChannel={setChannel} />
            )}

            {!collapsed && !timeline && (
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

            {panel.can_write && panel.window && <WindowBanner window={panel.window} />}

            {panel.can_write ? (
                <form onSubmit={(e) => { e.preventDefault(); post(panel.routes.send, body, setBody, template); }} className="flex flex-col gap-2">
                    {templates.length > 0 && (
                        <div>
                            <label htmlFor={`team-wa-template-${panel.team}`} className="text-xs font-bold text-neutral-700">
                                Modelo <span className="font-normal text-neutral-500">escrito a partir dos nossos emails · por aprovar na Meta</span>
                            </label>
                            <select
                                id={`team-wa-template-${panel.team}`}
                                value={template}
                                onChange={(e) => setTemplate(e.target.value)}
                                className="mt-1 min-h-[44px] w-full rounded-lg border border-neutral-300 px-3 text-sm"
                                data-testid="team-whatsapp-template"
                            >
                                <option value="" disabled={!windowOpen}>
                                    {windowOpen ? "Sem modelo (texto livre)" : "Sem modelo (só com a janela aberta)"}
                                </option>
                                {templates.map((t) => (
                                    <option key={t.key} value={t.key}>{t.label}</option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div className="flex flex-col gap-2 sm:flex-row">
                        {template ? (
                            <div className="min-w-0 flex-1">
                                <p
                                    id={`team-wa-body-${panel.team}`}
                                    className="whitespace-pre-wrap break-words rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-700"
                                    data-testid="team-whatsapp-template-text"
                                >
                                    {templates.find((t) => t.key === template)?.text ?? ""}
                                </p>
                                <p className="mt-1 text-xs text-neutral-500" data-testid="team-whatsapp-template-fixed">
                                    O texto do modelo não se altera: é o que a Meta aprova.
                                </p>
                            </div>
                        ) : (
                            <>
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
                            </>
                        )}
                        <button type="submit" disabled={busy || (!template && !body.trim())} className="min-h-[44px] rounded-full bg-emerald-600 px-5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:bg-neutral-300 disabled:text-neutral-600 sm:self-start">
                            {busy ? "A registar…" : "Enviar"}
                        </button>
                    </div>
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


const CHANNELS = [
    { key: "all", label: "Tudo" },
    { key: "whatsapp", label: "WhatsApp" },
    { key: "email", label: "Email" },
];

// LF-1772 — linha do tempo única, mais recente em cima.
function Timeline({ items, channel, setChannel }) {
    const shown = channel === "all" ? items : items.filter((i) => i.channel === channel);
    return (
        <div className="mb-3" data-testid="team-communications-timeline">
            <div className="mb-2 flex flex-wrap gap-2" role="group" aria-label="Filtrar por canal">
                {CHANNELS.map((c) => (
                    <button
                        key={c.key}
                        type="button"
                        onClick={() => setChannel(c.key)}
                        aria-pressed={channel === c.key}
                        className={`min-h-[36px] rounded-full border px-4 text-xs font-bold ${channel === c.key ? "border-neutral-900 bg-neutral-900 text-white" : "border-neutral-300 bg-white text-neutral-700"}`}
                    >
                        {c.label}
                    </button>
                ))}
            </div>
            <ul className="max-h-[28rem] space-y-2 overflow-y-auto rounded-2xl bg-neutral-50 p-3" data-testid="team-whatsapp-messages">
                {shown.length === 0 && (
                    <li className="py-4 text-center text-sm text-neutral-500">Ainda não há comunicações{channel === "all" ? "" : " neste canal"}.</li>
                )}
                {shown.map((i) => {
                    const out = i.direction === "outbound";
                    return (
                        <li key={i.key} className="flex items-start gap-2" data-channel={i.channel} data-direction={i.direction}>
                            <span className={`mt-1 w-20 shrink-0 rounded-full px-2 py-0.5 text-center text-[11px] font-bold ${i.channel === "email" ? "bg-sky-100 text-sky-900" : "bg-emerald-100 text-emerald-900"}`}>
                                {i.channel === "email" ? "Email" : "WhatsApp"}
                            </span>
                            <div className={`min-w-0 flex-1 rounded-2xl border px-3 py-2 ${out ? "border-amber-100 bg-amber-50/60" : "border-neutral-200 bg-white"}`}>
                                <p className="flex flex-wrap justify-between gap-2 text-[11px] font-bold text-neutral-600">
                                    <span>{i.author}</span>
                                    <span className="font-normal text-neutral-500">{i.at_formatted}</span>
                                </p>
                                <p className="whitespace-pre-wrap break-words text-sm text-neutral-900">{i.body}</p>
                                <p className="mt-1 text-[11px]">
                                    <span className="rounded-full bg-amber-100 px-2 py-0.5 font-bold text-amber-900" data-testid="team-whatsapp-status">{i.status_label}</span>
                                </p>
                            </div>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

// LF-1772 — a janela de 24 h da Meta.
function WindowBanner({ window: w }) {
    return w.open ? (
        <p className="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800" data-testid="team-whatsapp-window" data-open="true">
            Janela aberta até {w.until_formatted}: pode escrever livremente.
        </p>
    ) : (
        <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="team-whatsapp-window" data-open="false">
            Janela de 24 h fechada: o cliente não escreveu nas últimas 24 h, por isso só pode enviar um modelo.
        </p>
    );
}
