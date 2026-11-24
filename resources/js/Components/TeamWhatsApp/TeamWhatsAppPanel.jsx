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
//
// LF-1772 (fatia 2): separador «Reunião» ao lado do WhatsApp — plataforma,
// ligação, data e hora, «A Mida entra e faz a ata». O convite segue por email
// e WhatsApp (simulação); as reuniões aparecem na linha do tempo.
//
// LF-100389 phase 2 (PR 1): the same panel on the insurance proposal page (one
// conversation per proposal, shown whole on its policy). The proposal's
// automatic template sends («proposta recebida», «apólice emitida») show in it,
// named, with their real delivery status; each status chip is coloured by its
// meaning (status_tone from the server).
import { useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaWhatsapp } from "react-icons/fa";
import { defaultTemplateKey, loadCollapsed, saveCollapsed, unseenInbound } from "@/lib/whatsappPanel";
import { TONES } from "@/lib/statusStyles";

// The host page's card and heading, so the panel matches its neighbours (as ContactConsentSection).
const LOOKS = {
    policy: { card: "bg-white rounded-2xl shadow-sm p-4 sm:p-6", title: "mb-3 text-lg font-bold text-neutral-900" },
    proposal: { card: "rounded-2xl bg-white p-4 sm:p-6 lg:p-8", title: "mb-4 text-xl font-bold uppercase text-primary" },
};

// Server tone (WhatsAppMessage::STATUS_LABELS, TeamWhatsApp::statusTone) → the platform's status tokens.
// A simulation, and any item without a tone (emails, meetings, real estate),
// keeps the phase-1 look (UX review U5): not a warning, never near «Falhou».
const STATUS_TONE = { ok: "success", info: "info", danger: "danger", neutral: "neutral", warning: "warning", simulated: "simulation" };

export const statusChipClass = (tone) => {
    const t = TONES[STATUS_TONE[tone] ?? "simulation"];
    return `${t.bg} ${t.text}`;
};

// U4/U7: to whom an automatic send went, and why it did not go (credit's wording, from the server).
const sendDetails = (item) => (
    <>
        {item.recipient && <p className="text-[11px] text-neutral-600" data-testid="team-whatsapp-recipient">{item.recipient}</p>}
        {item.failure && <p className="text-xs font-medium text-danger break-words" data-testid="team-whatsapp-failure">{item.failure}</p>}
    </>
);

export default function TeamWhatsAppPanel({ panel, userId, className = "mb-6", look = "policy" }) {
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
    const [composer, setComposer] = useState("whatsapp");
    // U15: after a send the focus goes back to where the user was writing, and
    // a polite live region says what happened (the toast is not read out).
    const bodyRef = useRef(null);
    const templateRef = useRef(null);
    const inboundRef = useRef(null);
    const [announce, setAnnounce] = useState("");
    const seen = useRef(new Set(messages.map((m) => m.id)));
    const unseen = useMemo(() => (collapsed ? unseenInbound(messages, seen.current) : 0), [collapsed, messages]);

    useEffect(() => {
        if (!collapsed) messages.forEach((m) => seen.current.add(m.id));
    }, [collapsed, messages]);

    if (!panel) return null;

    const styles = LOOKS[look] ?? LOOKS.policy;
    const hasTemplates = messages.some((m) => m.template);
    // U1: the window is closed and no template is true yet (e.g. no policy): nothing can be sent.
    const nothingToSend = !windowOpen && templates.length === 0;

    const toggle = () => {
        const next = !collapsed;
        setCollapsed(next);
        saveCollapsed(storage, `team-${userId}`, next);
    };

    const post = (url, text, reset, tpl = "", { done = "", focus = null } = {}) => {
        if ((!tpl && !text.trim()) || busy) return;
        setBusy(true);
        setError(null);
        setAnnounce("");
        router.post(url, tpl ? { template: tpl } : { body: text }, {
            preserveScroll: true,
            // Without it Inertia remounts the page and the focus falls to <body>.
            preserveState: true,
            only: ["teamWhatsApp", "flash", "errors"],
            onSuccess: () => {
                reset("");
                setAnnounce(done);
                focus?.current?.focus();
            },
            onError: (errs) => setError(errs.body || errs.template || Object.values(errs)[0] || "Não foi possível registar a mensagem."),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className={`${styles.card} ${className}`} data-testid="team-whatsapp-panel" aria-label={`Comunicações ${panel.team_label}`}>
            {timeline && <h2 className={styles.title}>Comunicações</h2>}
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
                <button type="button" onClick={toggle} className="min-h-[44px] rounded-full px-3 text-xs font-bold text-success hover:bg-success-light" aria-expanded={!collapsed}>
                    {collapsed ? `${timeline ? "Mostrar comunicações" : "Mostrar conversa"} (${itemCount})` : "Recolher"}
                </button>
            </div>

            {/* U2/U3: whoever cannot write reads why first — the final blocker, or that this viewer only reads. */}
            {!panel.can_write && panel.write_blocked_label && (
                <p role="status" className="mb-3 rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm font-bold text-neutral-800" data-testid="team-whatsapp-read-only">
                    {panel.write_blocked_label}
                </p>
            )}

            {panel.simulation && (
                <p className="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="team-whatsapp-simulation-note">
                    <strong>Modo de simulação.</strong> As mensagens da equipa não são enviadas ao cliente: ficam registadas como «Simulação — não enviado».
                    {hasTemplates && " Os envios automáticos (modelos) mostram o estado real do envio."}
                </p>
            )}

            {panel.consent && <p className={`mb-3 text-xs ${panel.consent.ok ? "text-emerald-700" : "text-neutral-600"}`}>{panel.consent.label}</p>}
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
                                    {m.template && <p className="text-xs font-bold text-neutral-800" data-testid="team-whatsapp-template-name">{m.template}</p>}
                                    {sendDetails(m)}
                                    <p className="whitespace-pre-wrap break-words text-sm text-neutral-900">{m.body}</p>
                                    <p className="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-neutral-500">
                                        <span>{m.at_formatted}</span>
                                        <span className={`rounded-full px-2 py-0.5 font-bold ${statusChipClass(m.status_tone)}`} data-testid="team-whatsapp-status" data-tone={m.status_tone ?? "simulated"}>{m.status_label}</span>
                                    </p>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {panel.can_write && panel.meeting && (
                <div className="mb-3 flex gap-2" role="tablist" aria-label="Nova comunicação">
                    {[{ key: "whatsapp", label: "WhatsApp" }, { key: "meeting", label: "Reunião" }].map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={composer === t.key}
                            onClick={() => setComposer(t.key)}
                            className={`min-h-[44px] rounded-full border px-4 text-sm font-bold ${composer === t.key ? "border-neutral-900 bg-neutral-900 text-white" : "border-neutral-300 bg-white text-neutral-700"}`}
                            data-testid={`team-composer-tab-${t.key}`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>
            )}

            {panel.can_write && panel.window && composer !== "meeting" && <WindowBanner window={panel.window} nothingToSend={nothingToSend} />}

            {panel.can_write && panel.meeting && composer === "meeting" ? (
                <MeetingForm meeting={panel.meeting} team={panel.team} />
            ) : panel.can_write && !nothingToSend ? (
                <form onSubmit={(e) => { e.preventDefault(); post(panel.routes.send, body, setBody, template, { done: "Mensagem registada como simulação — não foi enviada ao cliente.", focus: template ? templateRef : bodyRef }); }} className="flex flex-col gap-2">
                    {templates.length > 0 && (
                        <div>
                            <label htmlFor={`team-wa-template-${panel.team}`} className="text-xs font-bold text-neutral-700">
                                Modelo <span className="font-normal text-neutral-500">escrito a partir dos nossos emails · por aprovar na Meta</span>
                            </label>
                            <select
                                id={`team-wa-template-${panel.team}`}
                                ref={templateRef}
                                value={template}
                                onChange={(e) => setTemplate(e.target.value)}
                                className="mt-1 min-h-[44px] w-full rounded-lg border border-neutral-300 px-3 text-base sm:text-sm"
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
                                    ref={bodyRef}
                                    value={body}
                                    onChange={(e) => setBody(e.target.value)}
                                    maxLength={panel.max_body}
                                    rows={2}
                                    placeholder="Escrever ao cliente (simulação — não é enviado)"
                                    className="min-h-[44px] flex-1 rounded-lg border border-neutral-300 px-3 py-2 text-base focus:border-success focus:ring-success sm:text-sm"
                                />
                            </>
                        )}
                        {/* U8: clear of the floating Mida button on a phone. */}
                        <div className="mr-14 grid sm:mr-0 sm:block sm:self-start">
                            <button type="submit" disabled={busy || (!template && !body.trim())} className="min-h-[44px] rounded-full bg-emerald-600 px-5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:bg-neutral-300 disabled:text-neutral-600 sm:self-start">
                                {busy ? "A registar…" : "Enviar"}
                            </button>
                        </div>
                    </div>
                </form>
            ) : null}

            {panel.can_simulate_inbound && (
                <details className="mt-3 mr-16 rounded-lg border border-dashed border-neutral-300 bg-neutral-50 px-3 py-2 sm:mr-0" data-testid="team-whatsapp-dev-inbound">
                    <summary className="cursor-pointer text-xs font-bold text-neutral-600">Simular mensagem do cliente (só DEV)</summary>
                    <form onSubmit={(e) => { e.preventDefault(); post(panel.routes.simulate_inbound, inbound, setInbound, "", { done: "Mensagem do cliente simulada.", focus: inboundRef }); }} className="mt-2 flex flex-col gap-2 sm:flex-row">
                        <label htmlFor={`team-wa-inbound-${panel.team}`} className="sr-only">Mensagem do cliente (simulada)</label>
                        <input
                            id={`team-wa-inbound-${panel.team}`}
                            ref={inboundRef}
                            value={inbound}
                            onChange={(e) => setInbound(e.target.value)}
                            maxLength={panel.max_body}
                            placeholder="O que o cliente responde"
                            className="min-h-[44px] flex-1 rounded-lg border border-neutral-300 px-3 py-2 text-base sm:text-sm"
                        />
                        <button type="submit" disabled={busy || !inbound.trim()} className="min-h-[44px] rounded-full border border-neutral-300 bg-white px-4 text-sm font-bold text-neutral-700 disabled:opacity-50">
                            Simular recebida
                        </button>
                    </form>
                </details>
            )}

            {error && <p role="alert" className="mt-2 text-sm text-danger">{error}</p>}
            <p className="sr-only" role="status" aria-live="polite" data-testid="team-whatsapp-announce">{announce}</p>
        </section>
    );
}


const CHANNELS = [
    { key: "all", label: "Tudo" },
    { key: "whatsapp", label: "WhatsApp" },
    { key: "email", label: "Email" },
    { key: "meeting", label: "Reuniões" },
];

const CHIP = {
    email: { label: "Email", cls: "bg-sky-100 text-sky-900" },
    meeting: { label: "Reunião", cls: "bg-violet-100 text-violet-900" },
    whatsapp: { label: "WhatsApp", cls: "bg-emerald-100 text-emerald-900" },
};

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
                        className={`min-h-[44px] rounded-full border px-4 text-xs font-bold ${channel === c.key ? "border-neutral-900 bg-neutral-900 text-white" : "border-neutral-300 bg-white text-neutral-700"}`}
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
                        // U8: on a narrow screen the channel chip sits above the card, so the card keeps the width.
                        <li key={i.key} className="flex flex-col gap-1 sm:flex-row sm:items-start sm:gap-2" data-channel={i.channel} data-direction={i.direction}>
                            <span className={`shrink-0 self-start rounded-full px-2 py-0.5 text-center text-[11px] font-bold sm:mt-1 sm:w-20 ${(CHIP[i.channel] ?? CHIP.whatsapp).cls}`}>
                                {(CHIP[i.channel] ?? CHIP.whatsapp).label}
                            </span>
                            <div className={`min-w-0 flex-1 rounded-2xl border px-3 py-2 ${out ? "border-amber-100 bg-amber-50/60" : "border-neutral-200 bg-white"}`}>
                                {/* U6: the date always on the author's line, at the right, at every width. */}
                                <p className="flex items-start justify-between gap-2 text-[11px] font-bold text-neutral-600">
                                    <span className="min-w-0 break-words">{i.author}</span>
                                    <span className="shrink-0 whitespace-nowrap font-normal text-neutral-500">{i.at_formatted}</span>
                                </p>
                                {i.template && <p className="text-xs font-bold text-neutral-800" data-testid="team-whatsapp-template-name">{i.template}</p>}
                                {sendDetails(i)}
                                <p className="whitespace-pre-wrap break-words text-sm text-neutral-900">{i.body}</p>
                                <p className="mt-1 flex flex-wrap items-center gap-2 text-[11px]">
                                    <span className={`rounded-full px-2 py-0.5 font-bold ${statusChipClass(i.status_tone)}`} data-testid="team-whatsapp-status" data-tone={i.status_tone ?? "simulated"}>{i.status_label}</span>
                                    {i.join_url && (
                                        <a href={i.join_url} target="_blank" rel="noopener noreferrer" className="font-bold text-neutral-700 underline">Abrir ligação</a>
                                    )}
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
function WindowBanner({ window: w, nothingToSend = false }) {
    return w.open ? (
        <p className="mb-3 rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800" data-testid="team-whatsapp-window" data-open="true">
            Janela aberta até {w.until_formatted}: pode escrever livremente.
        </p>
    ) : (
        <p className="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="team-whatsapp-window" data-open="false">
            {nothingToSend
                ? "Janela de 24 h fechada e ainda não há modelo para esta fase: só será possível escrever quando o cliente enviar uma mensagem."
                : "Janela de 24 h fechada: o cliente não escreveu nas últimas 24 h, por isso só pode enviar um modelo."}
        </p>
    );
}

// LF-1772 (fatia 2) — marcar uma reunião. O servidor valida tudo (ligação da
// plataforma, data no futuro, declaração do organizador com a Mida).
const CONSENT_TONE = { given: "text-emerald-700", withdrawn: "text-danger", refused: "text-danger", pending: "text-amber-800", none: "text-neutral-600" };

export function MeetingForm({ meeting, team }) {
    const [platform, setPlatform] = useState(meeting.platforms[0]?.key ?? "zoom");
    const [joinUrl, setJoinUrl] = useState("");
    const [startsAt, setStartsAt] = useState("");
    const [withMida, setWithMida] = useState(false);
    const [authority, setAuthority] = useState(false);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState({});
    // Refused or withdrawn: the client said no, the Mida cannot be booked (#1247 validation).
    const consentWithdrawn = ["withdrawn", "refused"].includes(meeting.consent?.state);

    const submit = (e) => {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setErrors({});
        router.post(meeting.route, { platform, join_url: joinUrl, starts_at: startsAt, with_mida: withMida, authority_confirmed: withMida && authority }, {
            preserveScroll: true,
            only: ["teamWhatsApp", "flash", "errors"],
            onSuccess: () => { setJoinUrl(""); setStartsAt(""); setWithMida(false); setAuthority(false); },
            onError: (errs) => setErrors(errs),
            onFinish: () => setBusy(false),
        });
    };

    const id = (k) => `team-meet-${k}-${team}`;
    return (
        <form onSubmit={submit} className="flex flex-col gap-3" data-testid="team-meeting-form">
            <div>
                <span className="text-xs font-bold text-neutral-700">Plataforma</span>
                <div className="mt-1 flex flex-wrap gap-2" role="group" aria-label="Plataforma">
                    {meeting.platforms.map((p) => (
                        <button key={p.key} type="button" aria-pressed={platform === p.key} onClick={() => setPlatform(p.key)}
                            className={`min-h-[44px] rounded-full border px-4 text-sm font-bold ${platform === p.key ? "border-neutral-900 bg-neutral-900 text-white" : "border-neutral-300 bg-white text-neutral-700"}`}>
                            {p.label}
                        </button>
                    ))}
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <label htmlFor={id("url")} className="text-xs font-bold text-neutral-700">Ligação da reunião</label>
                    <input id={id("url")} type="url" inputMode="url" value={joinUrl} onChange={(e) => setJoinUrl(e.target.value)} placeholder="https://…" required
                        className="mt-1 min-h-[44px] w-full rounded-lg border border-neutral-300 px-3 text-base sm:text-sm" />
                    {errors.join_url && <p role="alert" className="mt-1 text-xs text-danger">{errors.join_url}</p>}
                </div>
                <div>
                    <label htmlFor={id("when")} className="text-xs font-bold text-neutral-700">Quando <span className="font-normal text-neutral-500">(hora de Lisboa)</span></label>
                    <input id={id("when")} type="datetime-local" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} required
                        className="mt-1 min-h-[44px] w-full rounded-lg border border-neutral-300 px-3 text-base sm:text-sm" />
                    {errors.starts_at && <p role="alert" className="mt-1 text-xs text-danger">{errors.starts_at}</p>}
                </div>
            </div>
            <label htmlFor={id("mida")} className="flex min-h-[44px] cursor-pointer items-center gap-3 rounded-lg bg-neutral-50 px-3">
                <input id={id("mida")} type="checkbox" checked={withMida} disabled={consentWithdrawn} onChange={(e) => setWithMida(e.target.checked)} className="h-5 w-5" />
                <span className="text-sm font-bold text-neutral-900">A Mida entra e faz a ata</span>
            </label>
            <p className={`-mt-1 text-xs ${CONSENT_TONE[meeting.consent?.state] ?? "text-neutral-600"}`} data-testid="team-meeting-consent" data-state={meeting.consent?.state}>
                {meeting.consent?.label}{meeting.consent?.at_formatted ? ` (${meeting.consent.at_formatted})` : ""}
            </p>
            {withMida && (
                <label htmlFor={id("authority")} className="flex cursor-pointer items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
                    <input id={id("authority")} type="checkbox" checked={authority} onChange={(e) => setAuthority(e.target.checked)} className="mt-0.5 h-5 w-5" />
                    <span className="text-xs text-amber-900">{meeting.authority_text}</span>
                </label>
            )}
            {errors.authority_confirmed && <p role="alert" className="text-xs text-danger">{errors.authority_confirmed}</p>}
            <p className="text-xs text-neutral-600">
                O convite segue {meeting.has_email ? "por email e por WhatsApp" : "por WhatsApp (sem email do cliente)"}, com a ligação. O WhatsApp fica registado como simulação.
            </p>
            <button type="submit" disabled={busy || !joinUrl.trim() || !startsAt || (withMida && !authority)}
                className="min-h-[44px] self-start rounded-full bg-neutral-900 px-5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:bg-neutral-300 disabled:text-neutral-600">
                {busy ? "A marcar…" : "Marcar reunião"}
            </button>
            {errors.platform && <p role="alert" className="text-xs text-danger">{errors.platform}</p>}
        </form>
    );
}
