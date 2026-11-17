// ProcessTimeline.jsx — LF-100452: a comunicação do processo numa só caixa.
//
// Substitui, no detalhe, os quatro cartões de antes (Notas, Conversa WhatsApp,
// Email do processo, Emails enviados) por um fio cronológico com filtros. O
// servidor decide que fontes cada cargo vê (ProcessTimeline::allowedSources) e
// o que cada item mostra; este componente só desenha o que recebeu — um cargo
// sem acesso a uma fonte nem sabe que ela existe. Os anexos abrem pelas rotas
// guardadas de sempre (process.email.attachment, process.whatsapp.media).
//
// LF-1469: tudo o que é comunicação do processo começa AQUI — os três botões
// «Criar nota», «Enviar WhatsApp» e «Enviar email» (o modal do email ao
// cliente, o mesmo do antigo botão solto junto ao titular) — e os filtros são
// cinco: Tudo · Notas · WhatsApp · Emails · Automáticos (lib/processTimeline,
// CHIPS). Cada entrada diz quem enviou e por onde (item.channel).
//
// Atualização automática: não há sondagem própria. O detalhe já pergunta de 30
// em 30 s à sentinela (LF-1087) e traz a `stateRevision` nova quando algo muda;
// quando essa prop muda, o fio volta a pedir a primeira página.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import axios from "axios";
import {
    FaChevronDown, FaEnvelope, FaVideo, FaFileSignature, FaPaperclip, FaPaperPlane, FaReply, FaRobot, FaSearch, FaStickyNote, FaSpinner, FaWhatsapp,
} from "react-icons/fa";
import { handleToast } from "@/Components/toast";
import { useCollapseMemory } from "@/lib/collapseMemory";
import WhatsAppMedia from "@/Components/ProcessManagement/WhatsAppMedia";
import { AttachmentChip, Composer, DaySummary, EmailBody, SaveDocumentModal } from "@/Components/ProcessManagement/ProcessEmailCard";
import AiSummary from "@/Components/ProcessEmail/AiSummary";
import { ClientEmailLinks, ComposeModal, ReplyDocument, useClientEmailState } from "@/Components/ProcessManagement/ClientEmailPanel";
import { dayLabel } from "@/lib/processEmail";
import { groupRuns, groupBlocksByDay, loadCollapsed, markSeen, saveCollapsed, seenMessageKeys, unseenRunInbound } from "@/lib/whatsappPanel";
import {
    DEFAULT_FILTERS, activeFilterCount, appendPage, anchorFilters, buildParams, channelsLabel, hashAnchor, loadFilters, mergeFresh, noteAudience, noteClientLabel, replySubject, saveFilters, visibleChips,
} from "@/lib/processTimeline";
import { useHolderNouns } from "@/lib/holderNouns";

// Uma cor e um ícone por origem. Classes escritas por extenso: o Tailwind não
// vê nomes montados em runtime.
const SOURCES = {
    note: { label: "Notas", one: "Nota", Icon: FaStickyNote, dot: "bg-amber-100 text-amber-700 ring-amber-200", bar: "border-amber-200" },
    whatsapp: { label: "WhatsApp", one: "WhatsApp", Icon: FaWhatsapp, dot: "bg-emerald-100 text-emerald-700 ring-emerald-200", bar: "border-emerald-200" },
    email: { label: "Emails", one: "Email", Icon: FaEnvelope, dot: "bg-blue-100 text-blue-700 ring-blue-200", bar: "border-blue-200" },
    client_email: { label: "Emails", one: "Email ao cliente", Icon: FaEnvelope, dot: "bg-sky-100 text-sky-700 ring-sky-200", bar: "border-sky-200" },
    client_reply: { label: "Emails", one: "Resposta do cliente", Icon: FaFileSignature, dot: "bg-violet-100 text-violet-700 ring-violet-200", bar: "border-violet-200" },
    platform: { label: "Automáticos", one: "Automático", Icon: FaPaperPlane, dot: "bg-neutral-100 text-neutral-600 ring-neutral-200", bar: "border-neutral-200" },
    // LF-1628: a entrada e a saída do robô dos portais (do histórico do processo)
    // LF-1646: a permissão de WhatsApp dada/retirada (do histórico do processo)
    whatsapp_consent: { label: "WhatsApp", one: "Consentimento WhatsApp", Icon: FaWhatsapp, dot: "bg-emerald-100 text-emerald-700 ring-emerald-200", bar: "border-emerald-200" },
    portal_robot: { label: "Automáticos", one: "Robô dos portais", Icon: FaRobot, dot: "bg-neutral-100 text-neutral-600 ring-neutral-200", bar: "border-neutral-200" },
};

// Os ícones dos filtros (as chaves de CHIPS).
const CHIP_ICONS = { note: FaStickyNote, whatsapp: FaWhatsapp, email: FaEnvelope, platform: FaPaperPlane };

const DIRECTIONS = { in: "Recebido", out: "Enviado", internal: "Interna" };
const TONES = {
    ok: "bg-emerald-50 text-emerald-700",
    info: "bg-blue-50 text-blue-700",
    neutral: "bg-neutral-100 text-neutral-600",
    danger: "bg-red-100 text-red-700",
};
const PERIODS = [["all", "Sempre"], ["today", "Hoje"], ["7d", "Últimos 7 dias"], ["30d", "Últimos 30 dias"], ["custom", "Escolher datas…"]];

const errorText = (e, fallback) => e?.response?.data?.message || fallback;
const timeOf = (item) => String(item.at_formatted || "").slice(11);

function Chip({ tone = "neutral", children }) {
    return <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-bold ${TONES[tone] || TONES.neutral}`}>{children}</span>;
}

function SourceDot({ source }) {
    const { Icon, dot } = SOURCES[source] || SOURCES.platform;
    return (
        <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full ring-2 ${dot}`} aria-hidden="true">
            <Icon className="text-sm" />
        </span>
    );
}

function Body({ item, expanded }) {
    const holderNouns = useHolderNouns();
    const { source, meta } = item;
    if (source === "email") {
        if (meta.purged) return <p className="text-sm italic text-neutral-500">Conteúdo removido (o {holderNouns.one} retirou o consentimento).</p>;
        if (meta.truncated) return <p className="text-sm italic text-neutral-500">Não foi possível trazer o texto desta mensagem para a plataforma — abre-a no teu programa de email.</p>;
        return expanded ? (
            <>
                <EmailBody text={item.body} />
                {meta.body_cut && <p className="mt-1 text-xs italic text-neutral-500">Texto cortado: abre a mensagem no teu programa de email para o ver todo.</p>}
            </>
        ) : (
            <p className="line-clamp-2 break-words text-sm text-neutral-700">{item.preview || "Sem texto."}</p>
        );
    }
    if (source === "client_email" && meta.purged) return <p className="text-sm italic text-neutral-500">Conteúdo removido (o {holderNouns.one} retirou o consentimento).</p>;
    if (source === "client_reply") return null;
    const text = expanded ? item.body : item.preview;
    if (!text) return source === "whatsapp" && meta.media ? null : <p className="text-sm italic text-neutral-500">Sem texto.</p>;
    return <p className={`whitespace-pre-wrap break-words text-sm text-neutral-800 ${expanded ? "" : "line-clamp-2"}`}>{text}</p>;
}

// LF-1477: mensagens de WhatsApp consecutivas num bloco recolhível («Conversa
// WhatsApp · N mensagens»). Recolhido mostra só a mais recente. A preferência é
// a mesma do cartão antigo (uma por utilizador, todos os processos). Uma
// mensagem recebida nova com o bloco fechado só acende o selo; nunca o abre.
// Exceção: se o endereço aponta a uma mensagem do bloco (#tl-…), abre-se sem gravar.
function WhatsAppRun({ items, userId, highlight, renderEntry }) {
    const storage = typeof window !== "undefined" ? window.localStorage : null;
    const [collapsed, setCollapsed] = useState(() => loadCollapsed(storage, userId, items.length));
    // «Aberto nesta visita»: o sino / #tl-… destaca uma mensagem do bloco e o bloco
    // abre-se UMA vez, sem gravar a preferência e sem depender do destaque (que
    // desaparece ao fim de 4 s). Um clique na seta volta a mandar na preferência.
    const [visitOpen, setVisitOpen] = useState(false);
    useEffect(() => { if (highlight && items.some((i) => i.key === highlight)) setVisitOpen(true); }, [highlight]);
    const shut = collapsed && !visitOpen;
    // As «vistas» são por mensagem e valem para a página toda (whatsappPanel.js):
    // juntar dois blocos (filtro «WhatsApp») ou remontar não volta a contar lidas.
    useState(() => markSeen(items)); // o que existe ao montar já foi visto
    useEffect(() => { if (!shut) markSeen(items); }, [shut, items]);
    const unseen = shut ? unseenRunInbound(items, seenMessageKeys) : 0;
    const toggle = () => { const next = !shut; setVisitOpen(false); setCollapsed(next); saveCollapsed(storage, userId, next); };
    const last = items[0];
    return (
        <li className="relative pb-4 last:pb-0" data-testid="timeline-whatsapp-run">
            <div className="mb-2 flex items-center justify-between gap-2 rounded-xl bg-emerald-50 px-3 py-2">
                <p className="text-sm font-bold text-emerald-800">
                    Conversa WhatsApp · {items.length} mensagens
                    {shut && last.at_formatted && <span className="ml-2 text-xs font-normal text-emerald-700">{last.at_formatted}</span>}
                    {unseen > 0 && <span className="ml-2 rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-bold text-white" data-testid="whatsapp-unseen">{unseen} {unseen === 1 ? "nova" : "novas"}</span>}
                </p>
                <button type="button" onClick={toggle} className="text-accent p-1" title={shut ? "Expandir" : "Recolher"} aria-expanded={!shut}>
                    <FaChevronDown className={`transition-transform ${shut ? "-rotate-90" : ""}`} />
                </button>
            </div>
            <ol>{(shut ? [last] : items).map(renderEntry)}</ol>
        </li>
    );
}

export function Entry({ item, highlighted = false, expanded, onToggle, proposalId, canReply, onReply, canReplyClient = false, onReplyClient = null, clientActions = null, onSaveAttachment, saveCategoryOptions, holderOptions, footer = null, aiEnabled = false }) {
    const { source, meta } = item;
    const longer = (item.body || "").length > (item.preview || "").length + 1 || source === "email";
    // LF-100456: uma sugestão da triagem não tem texto na plataforma (só o índice).
    const showToggle = longer && !meta.candidate && !(source === "email" && (meta.purged || meta.truncated));
    const src = SOURCES[source] || SOURCES.platform;
    const audience = source === "note" ? noteAudience(meta.assigned_to, item.author.role) : null;
    const via = source === "note" ? channelsLabel(meta.delivery_channels) : null;
    const clientNote = noteClientLabel(item);

    return (
        <li id={`tl-${item.key.replace(":", "-")}`} className="relative flex gap-3 pb-4 last:pb-0 [&:last-child_.rail]:hidden">
            <div className="flex flex-col items-center">
                <SourceDot source={source} />
                <span className="rail mt-1 w-px flex-1 bg-neutral-200" aria-hidden="true" />
            </div>
            <div className={`min-w-0 flex-1 rounded-2xl border bg-white px-3 py-2 transition-shadow duration-500 ${item.status?.tone === "danger" ? "border-red-200 bg-red-50/50" : src.bar} ${highlighted ? "ring-2 ring-accent shadow-lg" : ""}`}>
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="text-sm font-bold text-neutral-900 break-words">{item.author.name}</span>
                    {item.author.role && <span className="text-[11px] text-neutral-500">{item.author.role}</span>}
                    <span className="text-[11px] text-neutral-500">· {src.one}</span>
                    {item.direction && DIRECTIONS[item.direction] && <Chip>{clientNote || DIRECTIONS[item.direction]}</Chip>}
                    {meta.whatsapp && <Chip tone={meta.whatsapp.tone}>WhatsApp: {meta.whatsapp.label}</Chip>}
                    {item.status && <Chip tone={item.status.tone}>{item.status.label}</Chip>}
                    {meta.automatic && <Chip>Automático</Chip>}
                    {meta.unread && <Chip tone="info">Novo</Chip>}
                    {(meta.badges || []).map((b) => <Chip key={b} tone="neutral">{b}</Chip>)}
                    <time dateTime={item.at} className="ml-auto text-[11px] text-neutral-500 whitespace-nowrap">{item.at_formatted}</time>
                </div>

                {item.title && source !== "note" && (
                    <p className="mt-1 text-sm font-semibold text-neutral-800 break-words">{item.title}</p>
                )}
                {source === "platform" && meta.subject && meta.subject !== item.title && (
                    <p className="text-xs font-medium text-neutral-700 break-words">{meta.subject}</p>
                )}

                <div className="mt-1">
                    <Body item={item} expanded={expanded} />
                    {source === "whatsapp" && (
                        <WhatsAppMedia
                            media={meta.media}
                            messageId={item.id}
                            proposalId={proposalId}
                            categoryOptions={saveCategoryOptions}
                            holderOptions={holderOptions}
                        />
                    )}
                </div>

                {aiEnabled && ((source === "email" && !meta.purged && !meta.truncated && !!item.body) || (source === "platform" && item.status?.key !== "failed" && !meta.purged && !!(meta.subject || item.body))) && (
                    <AiSummary
                        payload={{ type: "single_email", source_type: source === "platform" ? "proposal_email_log" : "process_email", source_id: item.id }}
                        label="Resumir este email com a MIDA"
                        className="mt-2"
                    />
                )}

                {item.recipients?.length > 0 && (
                    <p className="mt-1 text-[11px] text-neutral-500 break-words">
                        Para: {meta.recipient_name ? `${meta.recipient_name} — ` : ""}{item.recipients.join(", ")}
                        {meta.cc?.length ? ` · Cc: ${meta.cc.join(", ")}` : ""}
                    </p>
                )}
                {source === "whatsapp" && meta.phone && <p className="text-[11px] text-neutral-500">{meta.to_holder ? `(para ${meta.to_holder}) · ` : ""}{meta.phone}</p>}
                {/* LF-1469 (decisão 5): por onde saiu ou entrou. */}
                {item.channel?.label && <p className="text-[11px] text-neutral-500" data-testid="tl-channel">{item.channel.label}</p>}
                {source === "client_email" && meta.attachments_count > 0 && (
                    <p className="mt-1 text-[11px] text-neutral-500 break-words">
                        <FaPaperclip className="inline mr-1" aria-hidden="true" />
                        {meta.attachment_names?.length ? meta.attachment_names.join(", ") : `${meta.attachments_count} ${meta.attachments_count === 1 ? "anexo" : "anexos"}`}
                    </p>
                )}
                {source === "client_email" && (
                    <ClientEmailLinks
                        links={meta.links}
                        canValidate={meta.can_validate}
                        validating={clientActions?.validating}
                        closing={clientActions?.closing}
                        onValidate={clientActions?.validate}
                        onClose={clientActions?.closeLink}
                    />
                )}
                {source === "client_reply" && (
                    meta.documents?.length > 0 ? (
                        <ul className="mt-1 space-y-1 text-xs text-neutral-600">
                            {meta.documents.map((d) => (
                                <ReplyDocument key={d.id} doc={d} canValidate={meta.can_validate} validating={clientActions?.validating} onValidate={clientActions?.validate} />
                            ))}
                        </ul>
                    ) : (
                        <p className="mt-1 text-xs text-neutral-500">
                            {meta.purged
                                ? "Documento removido (RGPD)."
                                : `${meta.files_count} ${meta.files_count === 1 ? "documento assinado devolvido" : "documentos assinados devolvidos"}${meta.can_view_documents ? " — abre-o em Documentos do processo." : "."}`}
                        </p>
                    )
                )}
                {(audience || via) && (
                    <p className="mt-1 text-[11px] text-neutral-500">
                        {audience && <>Para: {audience}</>}
                        {audience && via && " · "}
                        {via && <>Via: {via}</>}
                    </p>
                )}
                {meta.error && (
                    <p className="mt-1 text-[11px] font-medium text-red-700 break-words">
                        Não foi enviado: {meta.error}{meta.attempts > 1 ? ` (${meta.attempts} tentativas)` : ""}
                    </p>
                )}
                {meta.insurance_attachment && meta.insurance_attachment !== "none" && (
                    <p className="text-[11px] text-neutral-500 truncate" title={meta.insurance_attachment_name || undefined}>
                        Simulação de seguro: {meta.insurance_attachment === "uploaded" ? "ficheiro carregado pela Gestora de Crédito" : "gerada pelo sistema a partir do mapa"}
                    </p>
                )}

                {item.attachments?.length > 0 && (
                    <div className="mt-2 flex flex-col gap-1">
                        {item.attachments.map((a) => <AttachmentChip key={a.id} attachment={a} onSave={onSaveAttachment} />)}
                    </div>
                )}

                <div className="mt-1 flex flex-wrap items-center justify-between gap-2">
                    {showToggle ? (
                        <button
                            type="button"
                            onClick={onToggle}
                            aria-expanded={expanded}
                            className="inline-flex items-center gap-1 min-h-[32px] sm:min-h-0 text-xs font-semibold text-primary hover:underline"
                        >
                            <FaChevronDown className={`transition-transform ${expanded ? "rotate-180" : ""}`} aria-hidden="true" />
                            {expanded ? "Mostrar menos" : "Ver tudo"}
                        </button>
                    ) : <span />}
                    {source === "email" && canReply && meta.can_reply && (
                        <button type="button" onClick={() => onReply(item)} className="inline-flex items-center gap-1 min-h-[32px] sm:min-h-0 text-xs font-bold text-primary hover:underline">
                            <FaReply aria-hidden="true" /> Responder
                        </button>
                    )}
                    {/* LF-1469 (decisão 6): responder a um email ao cliente abre o mesmo modal, com o assunto preenchido. */}
                    {source === "client_email" && canReplyClient && meta.can_reply && onReplyClient && (
                        <button type="button" onClick={() => onReplyClient(item)} className="inline-flex items-center gap-1 min-h-[32px] sm:min-h-0 text-xs font-bold text-primary hover:underline">
                            <FaReply aria-hidden="true" /> Responder
                        </button>
                    )}
                </div>
                {footer}
            </div>
        </li>
    );
}

/**
 * LF-1469 (decisão 1): os três botões de criar, dentro da caixa — «Criar nota»,
 * «Enviar WhatsApp» e «Enviar email». O email é o modal do email ao cliente
 * (titulares, cópia ao consultor, anexos, resposta sem login).
 */
export function ComposerButtons({ canWrite, canEmailClient, active = null, whatsappOk = false, whatsappHint = null, emailBlocked = null, pendingSigned = 0, onNote, onWhatsApp, onEmail, onZoomCall, onZoomReport, zoomAsk = null, zoomBusy = false, onZoomConfirm, onZoomCancel }) {
    if (!canWrite && !canEmailClient) return null;
    return (
        <div className="mb-4 flex flex-wrap items-center gap-2" role="group" aria-label="Escrever" data-testid="tl-composer-buttons">
            {canWrite && (
                <button type="button" onClick={onNote} className={`inline-flex items-center gap-2 min-h-[36px] rounded-full px-4 py-1.5 text-sm font-bold ${active === "note" ? "bg-accent text-white" : "bg-accent/10 text-accent hover:bg-accent/20"}`}>
                    <FaStickyNote aria-hidden="true" /> Criar nota
                </button>
            )}
            {canWrite && (
                <button
                    type="button"
                    onClick={onWhatsApp}
                    disabled={!whatsappOk}
                    title={whatsappOk ? undefined : (whatsappHint || "O WhatsApp não está disponível neste momento.")}
                    className={`inline-flex items-center gap-2 min-h-[36px] rounded-full px-4 py-1.5 text-sm font-bold disabled:opacity-50 disabled:cursor-not-allowed ${active === "whatsapp" ? "bg-emerald-600 text-white" : "bg-emerald-50 text-emerald-700 hover:bg-emerald-100"}`}
                >
                    <FaWhatsapp aria-hidden="true" /> Enviar WhatsApp
                </button>
            )}
            {canEmailClient && (
                <button
                    type="button"
                    onClick={onEmail}
                    title={emailBlocked || undefined}
                    className="inline-flex items-center gap-2 min-h-[36px] rounded-full px-4 py-1.5 text-sm font-bold bg-blue-50 text-blue-700 hover:bg-blue-100"
                >
                    <FaEnvelope aria-hidden="true" /> Enviar email
                </button>
            )}
            {pendingSigned > 0 && (
                <span className="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800">
                    {pendingSigned} {pendingSigned === 1 ? "documento assinado por validar" : "documentos assinados por validar"}
                </span>
            )}
            {canEmailClient && (
                <>
                    <ZoomButton label="Chamada Zoom" onClick={onZoomCall} />
                    <ZoomButton label="Relatório Zoom" onClick={onZoomReport} />
                </>
            )}
            {canEmailClient && zoomAsk && (
                <div className="basis-full rounded-xl border border-neutral-200 bg-neutral-50 p-3 text-sm" role="alertdialog" aria-label="Zoom" data-testid="tl-zoom-confirm">
                    <p className="mb-2 text-neutral-700">Funcionalidade em preparação. Registar o pedido na timeline?</p>
                    <div className="flex gap-2">
                        <button type="button" onClick={onZoomConfirm} disabled={zoomBusy} className="min-h-[36px] rounded-full bg-primary px-4 py-1.5 text-sm font-bold text-white disabled:opacity-50">Registar</button>
                        <button type="button" onClick={onZoomCancel} disabled={zoomBusy} className="min-h-[36px] rounded-full border border-neutral-300 px-4 py-1.5 text-sm font-bold text-neutral-600 hover:bg-neutral-100">Cancelar</button>
                    </div>
                </div>
            )}
            {/* LF-1469 — a explicação de porque o WhatsApp está indisponível deixa
                de ocupar uma linha ao lado dos botões: passa para o tooltip do
                próprio botão «Enviar WhatsApp» (title={whatsappHint}, acima). */}
        </div>
    );
}

/** LF-1478 (fase 1): botão Zoom com a etiqueta «em breve». */
function ZoomButton({ label, onClick }) {
    return (
        <button type="button" onClick={onClick} className="inline-flex items-center gap-2 min-h-[36px] rounded-full px-4 py-1.5 text-sm font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100">
            <FaVideo aria-hidden="true" /> {label}
            <span className="rounded-full bg-indigo-200 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-indigo-900">em breve</span>
        </button>
    );
}

/** Os filtros por origem: «Tudo» e os que o cargo vê (visibleChips), com as contagens. */
export function FilterChips({ chips, total, active, onPick }) {
    return (
        // flex-wrap (revisão B): a 390 px os cinco filtros passam à linha seguinte em vez de fugirem do ecrã.
        <div className="mb-3 flex flex-wrap gap-2 pb-1" role="tablist" aria-label="Filtrar por origem" data-testid="tl-chips">
            {[{ key: "all", label: "Tudo", count: total }, ...chips].map((c) => {
                const on = active === c.key;
                const Icon = CHIP_ICONS[c.key];
                return (
                    <button
                        key={c.key}
                        type="button"
                        role="tab"
                        aria-selected={on}
                        onClick={() => onPick(c.key)}
                        className={`inline-flex shrink-0 min-h-[36px] items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold ${on ? "bg-primary text-white" : "border border-neutral-300 text-neutral-600 hover:bg-neutral-50"}`}
                    >
                        {Icon && <Icon aria-hidden="true" />}
                        {c.label}
                        <span className={on ? "text-white/80" : "text-neutral-500"}>{c.count}</span>
                    </button>
                );
            })}
        </div>
    );
}

export default function ProcessTimeline({
    proposalId,
    detailKey = null, // LF-100373: a chave do URL (número); o id só serve de recurso
    revision = null,
    userId = null,
    canAddNote = false,
    canEmailClient = false,
    whatsappMeta = null,
    whatsappHint = null,
    renderNoteComposer = null,
    saveCategoryOptions = [],
    holderOptions = [],
    onDocumentsChanged,
    onConfirmCandidate = null,
    onRejectCandidate = null,
    notice = null,
}) {
    const holderNouns = useHolderNouns();
    const [filters, setFilters] = useState(() => {
        const anchor = typeof window !== "undefined" ? hashAnchor(window.location.hash) : null;
        return anchor ? anchorFilters(anchor) : loadFilters(userId);
    });
    const [search, setSearch] = useState("");
    const [data, setData] = useState({ items: [], next: null, counts: {}, sources: [], chips: [], people: [], email: null, candidates: [], withdrawn: false });
    const [loading, setLoading] = useState(true);
    const [loadingMore, setLoadingMore] = useState(false);
    const [error, setError] = useState(null);
    const [open, setOpen] = useState(() => new Set());
    const [composer, setComposer] = useState(null); // null | "note" | "whatsapp" | { reply } (resposta num fio da caixa)
    // O modal do email ao cliente: null fechado; { subject } aberto (subject null = o padrão).
    const [clientModal, setClientModal] = useState(null);
    const [saving, setSaving] = useState(null);
    const [collapsed, setCollapsed] = useCollapseMemory("timeline");
    // O email ao cliente (LF-1469): o estado do compositor e as ações sobre os
    // links; validar ou fechar um link volta a pedir o fio.
    const reloadRef = useRef(null);
    const clientEmail = useClientEmailState(proposalId, canEmailClient && !collapsed, () => reloadRef.current?.());
    const requestRef = useRef(0);
    // Chegar de «Email dos processos» com #email-<id>, ou do sino do WhatsApp
    // com #conversa-whatsapp (e #email-do-processo): ver hashAnchor.
    const anchorRef = useRef(null);
    const hashRef = useRef(null);
    if (anchorRef.current === null && typeof window !== "undefined") {
        hashRef.current = hashAnchor(window.location.hash);
        anchorRef.current = hashRef.current?.key || "";
    }
    const sourceAnchor = !anchorRef.current && hashRef.current ? hashRef.current.source : "";
    // A timeline recolhida não carregaria nada: uma âncora abre-a.
    useEffect(() => { if (hashRef.current) setCollapsed(false); }, []);

    // A pesquisa só vai ao servidor depois de uma pausa na escrita.
    useEffect(() => {
        const id = setTimeout(() => setFilters((f) => (f.q === search ? f : { ...f, q: search })), 350);
        return () => clearTimeout(id);
    }, [search]);

    // Numa visita por âncora (#email-<id>) os filtros começam limpos; não se
    // gravam por cima dos guardados.
    useEffect(() => { if (!hashRef.current) saveFilters(userId, filters); }, [userId, filters]);

    // Uma pessoa que não existe NESTE processo não pode ficar a filtrar.
    useEffect(() => {
        if (filters.person && data.people.length && !data.people.some((p) => String(p.id) === String(filters.person))) {
            setFilters((f) => ({ ...f, person: "" }));
        }
    }, [data.people]);

    const params = useMemo(() => buildParams(filters), [filters]);
    const paramsKey = JSON.stringify(params);

    const fetchPage = useCallback(async (cursor = null) => {
        const res = await axios.get(route("process.timeline", { processId: detailKey || proposalId }), {
            params: { ...params, ...(cursor ? { cursor } : {}) },
        });
        if (typeof res.data?.unread === "number") {
            window.dispatchEvent(new CustomEvent("process-email:unread", { detail: res.data.unread }));
        }
        return res.data;
    }, [proposalId, detailKey, paramsKey]);

    // Primeira página: ao abrir e a cada mudança de filtro.
    useEffect(() => {
        // Recolhida não se lê nada: abrir o fio marca os emails como lidos.
        if (collapsed) return;
        const id = ++requestRef.current;
        setLoading(true);
        fetchPage()
            .then((d) => {
                if (id !== requestRef.current) return;
                setData((prev) => ({ ...prev, ...pickFirst(d), items: d.items, next: d.next_cursor, counts: d.counts }));
                setError(null);
            })
            .catch((e) => id === requestRef.current && setError(errorText(e, "Não foi possível carregar a timeline do processo.")))
            .finally(() => id === requestRef.current && setLoading(false));
    }, [fetchPage, collapsed]);

    // A sentinela do detalhe trouxe uma revisão nova: algo mudou no servidor.
    const seenRevision = useRef(revision);
    useEffect(() => {
        if (revision === seenRevision.current) return;
        seenRevision.current = revision;
        if (collapsed) return;
        const id = requestRef.current;
        fetchPage()
            .then((d) => {
                if (id !== requestRef.current) return;
                setData((prev) => ({ ...prev, ...pickFirst(d), items: mergeFresh(prev.items, d.items, !!d.next_cursor), next: prev.items.length > d.items.length ? prev.next : d.next_cursor, counts: d.counts }));
            })
            .catch(() => {});
    }, [revision, fetchPage]);

    const loadMore = useCallback(async (all = false) => {
        setLoadingMore(true);
        const id = requestRef.current;
        try {
            let cursor = data.next;
            let fetched = [];
            let pages = 0;
            while (cursor && pages < (all ? 20 : 1)) {
                const d = await fetchPage(cursor);
                // O filtro mudou enquanto se carregava: estas páginas são de outro pedido.
                if (id !== requestRef.current) return;
                fetched = fetched.concat(d.items);
                cursor = d.next_cursor;
                pages++;
            }
            // Funde sobre o estado de AGORA: a sondagem pode ter trazido itens novos
            // enquanto as páginas vinham.
            setData((prev) => ({ ...prev, items: appendPage(prev.items, fetched), next: cursor }));
        } catch (e) {
            anchorDone.current = true; // uma falha não pode pôr a procura da âncora em ciclo
            handleToast({ message: errorText(e, "Não foi possível carregar mais."), type: "error" });
        } finally {
            setLoadingMore(false);
        }
    }, [data.next, fetchPage]);

    // O email do #email-<id> pode estar para lá da primeira página: carrega até
    // o encontrar (no máximo 20 páginas), abre-o, desce até ele e destaca-o.
    const [highlight, setHighlight] = useState(null);
    const anchorDone = useRef(false);
    const anchorTries = useRef(0);
    useEffect(() => {
        const key = anchorRef.current;
        if (sourceAnchor && !anchorDone.current && !loading) {
            // #conversa-whatsapp / #email-do-processo: o filtro já está posto;
            // desce até à primeira linha dessa fonte (ou, sem linhas, ao cartão).
            anchorDone.current = true;
            const first = data.items.find((i) => i.source === sourceAnchor);
            if (first) setHighlight(first.key);
            requestAnimationFrame(() => document.getElementById(first ? `tl-${first.key.replace(":", "-")}` : "timeline-do-processo")?.scrollIntoView({ behavior: "smooth", block: "center" }));
            setTimeout(() => setHighlight(null), 4000);
            return;
        }
        if (!key || anchorDone.current || loading) return;
        if (data.items.some((i) => i.key === key)) {
            anchorDone.current = true;
            setOpen((s) => new Set(s).add(key));
            setHighlight(key);
            requestAnimationFrame(() => document.getElementById(`tl-${key.replace(":", "-")}`)?.scrollIntoView({ behavior: "smooth", block: "center" }));
            setTimeout(() => setHighlight(null), 4000);
        } else if (data.next && !loadingMore && anchorTries.current < 20) {
            anchorTries.current += 1;
            loadMore(false);
        } else if (!data.next || anchorTries.current >= 20) {
            anchorDone.current = true;
        }
    }, [loading, loadingMore, data.items, data.next]);

    const set = (patch) => setFilters((f) => ({ ...f, ...patch }));
    const clear = () => { setSearch(""); setFilters({ ...DEFAULT_FILTERS }); };
    const toggle = (key) => setOpen((s) => { const n = new Set(s); n.has(key) ? n.delete(key) : n.add(key); return n; });
    const reload = () => {
        const id = requestRef.current;
        fetchPage().then((d) => id === requestRef.current && setData((p) => ({ ...p, items: mergeFresh(p.items, d.items, !!d.next_cursor), counts: d.counts }))).catch(() => {});
    };
    reloadRef.current = reload;

    // LF-100456 — «É deste processo» / «Não é» numa sugestão da triagem. Ligar
    // lê o email do servidor agora (como «Ligar a um processo» na página Email);
    // a primeira página volta a ser pedida, com os candidatos.
    const [deciding, setDeciding] = useState(null);
    const decideCandidate = async (item, confirm) => {
        if (confirm && !window.confirm("Ligar este email a este processo? Passa a aparecer no processo, para quem o gere.")) return;
        setDeciding(item.key);
        try {
            const { data: r } = await axios.post(confirm ? item.meta.confirm_url : item.meta.reject_url, {}, { headers: { Accept: "application/json" } });
            handleToast({ message: r?.message || (confirm ? "Email ligado ao processo." : "Sugestão rejeitada."), type: "success" });
            const id = requestRef.current;
            const d = await fetchPage();
            if (id === requestRef.current) setData((p) => ({ ...p, items: mergeFresh(p.items, d.items, !!d.next_cursor), counts: d.counts, ...pickFirst(d) }));
            if (confirm) onDocumentsChanged?.();
        } catch (e) {
            handleToast({ message: errorText(e, "Não foi possível tratar a sugestão."), type: "error" });
        } finally {
            setDeciding(null);
        }
    };
    const confirmCandidate = onConfirmCandidate || ((item) => decideCandidate(item, true));
    const rejectCandidate = onRejectCandidate || ((item) => decideCandidate(item, false));

    const chips = visibleChips(data.chips, data.sources, data.counts);
    const total = Object.values(data.counts).reduce((a, b) => a + b, 0);
    const groups = groupBlocksByDay(groupRuns(data.items));
    const filtered = activeFilterCount(filters) > 0 || filters.source !== "all";
    const emailCtx = data.email;
    const canEmail = !!emailCtx && !data.withdrawn;
    const canWrite = canAddNote && typeof renderNoteComposer === "function";
    const clientState = clientEmail.state;
    const clientReady = canEmailClient && !!clientState && !data.withdrawn;
    const openClientModal = async (subject = null) => {
        await clientEmail.load();
        setClientModal({ subject });
    };
    const whatsappOk = whatsappMeta?.reply_state === "ok";
    const allOpen = data.items.length > 0 && data.items.every((i) => open.has(i.key));

    const closeComposer = () => setComposer(null);

    // LF-1478 (fase 1): «Chamada Zoom» / «Relatório Zoom» só registam o pedido na timeline.
    const [zoomAsk, setZoomAsk] = useState(null);
    const [zoomBusy, setZoomBusy] = useState(false);
    const confirmZoom = async () => {
        setZoomBusy(true);
        try {
            await axios.post(route("process.zoom-request", { id: proposalId }), { kind: zoomAsk });
            handleToast({ message: "Pedido registado na timeline.", type: "success" });
            setZoomAsk(null);
            reload();
        } catch (e) {
            handleToast({ message: errorText(e, "Não foi possível registar o pedido."), type: "error" });
        } finally {
            setZoomBusy(false);
        }
    };

    return (
        <div id="timeline-do-processo" className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between gap-2 mb-1">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Comunicação do processo</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"} aria-expanded={!collapsed}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>
            {!collapsed && (
                <>
                    <p className="mb-4 text-xs text-neutral-500">Notas, WhatsApp, emails e envios automáticos, do mais recente para o mais antigo. Atualiza sozinha.</p>
                    {whatsappOk && whatsappMeta?.window_expires_at_formatted && (
                        <p className="mb-3 text-xs text-neutral-500">A janela de 24 horas do WhatsApp está aberta até {whatsappMeta.window_expires_at_formatted}.</p>
                    )}

                    {notice}

                    {/* Escrever (LF-1469): os três botões, com nomes que dizem o que fazem. */}
                    <ComposerButtons
                        canWrite={canWrite}
                        canEmailClient={canEmailClient}
                        active={composer}
                        whatsappOk={whatsappOk}
                        whatsappHint={whatsappHint}
                        emailBlocked={clientState?.refusal || (data.withdrawn ? (data.withdrawn_signed === false ? 'O consentimento RGPD deste processo expirou ou não foi dado.' : `O ${holderNouns.one} retirou o consentimento RGPD.`) : null)}
                        pendingSigned={clientEmail.pending}
                        onNote={() => setComposer("note")}
                        onWhatsApp={() => setComposer("whatsapp")}
                        onEmail={() => openClientModal(null)}
                        onZoomCall={() => setZoomAsk("call")}
                        onZoomReport={() => setZoomAsk("report")}
                        zoomAsk={zoomAsk}
                        zoomBusy={zoomBusy}
                        onZoomConfirm={confirmZoom}
                        onZoomCancel={() => setZoomAsk(null)}
                    />
                    {(composer === "note" || composer === "whatsapp") && canWrite && (
                        <div className="mb-5 rounded-2xl border border-neutral-200 bg-neutral-50 p-3 sm:p-4">
                            {renderNoteComposer({ preset: composer, onDone: closeComposer, onCancel: closeComposer })}
                        </div>
                    )}
                    {typeof composer === "object" && composer?.reply && canEmail && (
                        <div className="mb-5">
                            <Composer
                                key={composer.reply?.id || "new"}
                                data={emailCtx}
                                replyTo={composer.reply}
                                proposalId={proposalId}
                                onCancel={closeComposer}
                                onSent={() => { closeComposer(); reload(); }}
                            />
                        </div>
                    )}

                    {/* Filtros (LF-1469, decisão 3): Tudo · Notas · WhatsApp · Emails · Automáticos. */}
                    <FilterChips chips={chips} total={total} active={filters.source} onPick={(key) => set({ source: key })} />
                    <div className="mb-4 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                        <label className="relative block">
                            <span className="sr-only">Pesquisar</span>
                            <FaSearch className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-neutral-400" aria-hidden="true" />
                            <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} maxLength={100} placeholder="Pesquisar no texto…" className="w-full rounded-lg border-neutral-300 pl-8 text-sm" />
                        </label>
                        <label className="block">
                            <span className="sr-only">Sentido</span>
                            <select value={filters.direction} onChange={(e) => set({ direction: e.target.value })} className="w-full rounded-lg border-neutral-300 text-sm">
                                <option value="">Todos os sentidos</option>
                                <option value="in">Recebidos</option>
                                <option value="out">Enviados</option>
                                <option value="internal">Notas internas</option>
                            </select>
                        </label>
                        <label className="block">
                            <span className="sr-only">Pessoa</span>
                            <select value={filters.person} onChange={(e) => set({ person: e.target.value })} className="w-full rounded-lg border-neutral-300 text-sm" disabled={data.people.length === 0}>
                                <option value="">Todas as pessoas</option>
                                {data.people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                            </select>
                        </label>
                        <label className="block">
                            <span className="sr-only">Período</span>
                            <select value={filters.period} onChange={(e) => set({ period: e.target.value })} className="w-full rounded-lg border-neutral-300 text-sm">
                                {PERIODS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                            </select>
                        </label>
                        {filters.period === "custom" && (
                            <div className="flex items-center gap-2 sm:col-span-2 lg:col-span-4">
                                <label className="text-xs text-neutral-600">De <input type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => set({ from: e.target.value })} className="ml-1 rounded-lg border-neutral-300 text-sm" /></label>
                                <label className="text-xs text-neutral-600">até <input type="date" value={filters.to} min={filters.from || undefined} onChange={(e) => set({ to: e.target.value })} className="ml-1 rounded-lg border-neutral-300 text-sm" /></label>
                            </div>
                        )}
                    </div>
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-xs text-neutral-500" aria-live="polite">
                        <span>{loading ? "A carregar…" : `${data.items.length}${data.next ? "+" : ""} ${data.items.length === 1 ? "entrada" : "entradas"}${filtered ? " com estes filtros" : ""}`}</span>
                        <span className="flex items-center gap-3">
                            {data.items.length > 0 && (
                                <button type="button" className="font-semibold text-primary hover:underline" onClick={() => setOpen(allOpen ? new Set() : new Set(data.items.map((i) => i.key)))}>
                                    {allOpen ? "Recolher tudo" : "Expandir tudo"}
                                </button>
                            )}
                            {filtered && <button type="button" className="font-semibold text-primary hover:underline" onClick={clear}>Limpar filtros</button>}
                        </span>
                    </div>

                    {/* O fio */}
                    {error ? (
                        <p role="alert" className="text-sm text-red-700">{error}</p>
                    ) : !loading && data.items.length === 0 ? (
                        <p className="rounded-2xl bg-neutral-50 px-4 py-6 text-center text-sm text-neutral-500">
                            {filtered ? "Nada com estes filtros." : "Ainda não há comunicação neste processo."}
                            {filtered && <> <button type="button" className="font-semibold text-primary hover:underline" onClick={clear}>Ver tudo</button></>}
                        </p>
                    ) : (
                        <div className={loading ? "opacity-60 transition-opacity" : "transition-opacity"}>
                            {groups.map((g) => (
                                <section key={g.day} aria-label={dayLabel(g.day)} className="mb-2">
                                    <p className="mb-2 text-[11px] font-bold uppercase tracking-wide text-neutral-500">{dayLabel(g.day)}</p>
                                    {/* LF-100578: o resumo do dia da MIDA, como no antigo «Email do processo»:
                                        só nos dias com emails da caixa à vista e para quem vê o email do processo. */}
                                    {emailCtx && dayHasMailboxEmail(g) && (
                                        <div className="mb-2">
                                            <DaySummary
                                                day={g.day}
                                                summary={emailCtx.summaries?.[g.day]}
                                                aiEnabled={!!emailCtx.ai_enabled && !data.withdrawn}
                                                aiNotice={emailCtx.ai_notice}
                                                proposalId={proposalId}
                                                onDone={(s) => {
                                                    if (s?.day) {
                                                        setData((p) => (p.email ? { ...p, email: { ...p.email, summaries: { ...(p.email.summaries || {}), [s.day]: s } } } : p));
                                                        return;
                                                    }
                                                    // LF-1550: the pending poll calls onDone() with nothing; re-read the
                                                    // first page, which carries email.summaries.
                                                    const id = requestRef.current;
                                                    fetchPage().then((d) => id === requestRef.current && setData((p) => ({ ...p, ...pickFirst(d), items: mergeFresh(p.items, d.items, !!d.next_cursor), counts: d.counts }))).catch(() => {});
                                                }}
                                            />
                                        </div>
                                    )}
                                    <ol>
                                        {g.blocks.map((block) => {
                                            const renderEntry = (item) => (
                                                <Entry
                                                    key={item.key}
                                                    item={item}
                                                    highlighted={highlight === item.key}
                                                    expanded={open.has(item.key)}
                                                    onToggle={() => toggle(item.key)}
                                                    proposalId={proposalId}
                                                    canReply={canEmail && !!emailCtx.send?.allowed}
                                                    onReply={(it) => setComposer({ reply: { id: it.id, direction: it.direction, from_email: it.meta.from_email, to: it.recipients, cc: it.meta.cc, subject: it.title } })}
                                                    canReplyClient={clientReady && !clientState?.refusal}
                                                    onReplyClient={(it) => openClientModal(replySubject(it.meta.subject || it.title))}
                                                    clientActions={clientEmail}
                                                    onSaveAttachment={(a) => setSaving(a)}
                                                    saveCategoryOptions={saveCategoryOptions}
                                                    holderOptions={holderOptions}
                                                    aiEnabled={!!emailCtx?.ai_enabled && !data.withdrawn}
                                                />
                                            );
                                            return block.kind === "run"
                                                ? <WhatsAppRun key={block.key} items={block.items} userId={userId} highlight={highlight} renderEntry={renderEntry} />
                                                : renderEntry(block.item);
                                        })}
                                    </ol>
                                </section>
                            ))}
                            {data.next && (
                                <div className="mt-3 flex flex-wrap items-center gap-3 border-t border-neutral-100 pt-3">
                                    <button type="button" onClick={() => loadMore(false)} disabled={loadingMore} className="rounded-full border border-neutral-300 px-4 py-1.5 text-sm font-bold text-neutral-700 hover:bg-neutral-50 disabled:opacity-60">
                                        {loadingMore ? <FaSpinner className="inline animate-spin" aria-label="A carregar" /> : "Mais antigos"}
                                    </button>
                                    <button type="button" onClick={() => loadMore(true)} disabled={loadingMore} className="text-sm font-semibold text-primary hover:underline disabled:opacity-60">Ver tudo</button>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Ponto de extensão da LF-100456: os emails que a triagem acha que
                        são deste processo, à espera de confirmação. O servidor devolve
                        `candidates` (só os da caixa de quem está a ver); cada um tem o
                        formato de um item da timeline e é confirmado/rejeitado aqui. */}
                    {emailCtx && (
                    <details className="mt-5 rounded-2xl border border-dashed border-neutral-300 bg-neutral-50 px-4 py-3" data-testid="timeline-candidates">
                        <summary className="cursor-pointer text-sm font-bold text-neutral-700">
                            Emails que podem ser deste processo <span className="font-normal text-neutral-500">({data.candidates.length})</span>
                        </summary>
                        {data.candidates.length === 0 ? (
                            <p className="mt-2 text-xs text-neutral-500">Quando a triagem encontrar emails que possam pertencer a este processo, aparecem aqui para confirmares ou rejeitares. Nada entra na timeline sem a tua confirmação.</p>
                        ) : (
                            <ol className="mt-3">
                                {data.candidates.map((item) => (
                                    <Entry
                                        key={item.key}
                                        item={item}
                                        expanded={open.has(item.key)}
                                        onToggle={() => toggle(item.key)}
                                        proposalId={proposalId}
                                        canReply={false}
                                        onSaveAttachment={() => {}}
                                        saveCategoryOptions={saveCategoryOptions}
                                        holderOptions={holderOptions}
                                        footer={
                                            <div className="mt-2 flex flex-wrap items-center gap-2">
                                                <button type="button" onClick={() => confirmCandidate(item)} disabled={deciding === item.key} className="rounded-full bg-primary px-3 py-1 text-xs font-bold text-white disabled:opacity-60" data-testid="candidate-confirm">É deste processo</button>
                                                <button type="button" onClick={() => rejectCandidate(item)} disabled={deciding === item.key} className="rounded-full border border-neutral-300 px-3 py-1 text-xs font-bold text-neutral-600 disabled:opacity-60" data-testid="candidate-reject">Não é</button>
                                                {item.meta?.open_url && <a href={item.meta.open_url} className="text-xs font-semibold text-primary hover:underline">Ler na caixa de email</a>}
                                            </div>
                                        }
                                    />
                                ))}
                            </ol>
                        )}
                    </details>
                    )}
                </>
            )}

            {canEmailClient && clientState && (
                <ComposeModal
                    open={!!clientModal}
                    state={clientState}
                    proposalId={proposalId}
                    initialSubject={clientModal?.subject || null}
                    onClose={() => setClientModal(null)}
                    onSent={() => {
                        setClientModal(null);
                        clientEmail.load();
                        reload();
                        onDocumentsChanged?.();
                    }}
                />
            )}

            {saving && emailCtx && (
                <SaveDocumentModal
                    attachment={saving}
                    data={emailCtx}
                    proposalId={proposalId}
                    onClose={() => setSaving(null)}
                    onSaved={() => { setSaving(null); reload(); onDocumentsChanged?.(); }}
                />
            )}
        </div>
    );
}

// Um dia com pelo menos um email da caixa (fonte «email», não apagado): o resumo
// do dia é sobre esses (ProcessEmailSummarizer); notas e WhatsApp não contam.
export function dayHasMailboxEmail(group) {
    return (group?.blocks || []).some((b) => b.kind !== "run" && b.item?.source === "email" && !b.item?.meta?.purged);
}

// O que só a primeira página traz (fontes, pessoas, contexto do email, candidatos).
function pickFirst(d) {
    return {
        ...(d.sources ? { sources: d.sources } : {}),
        ...(d.chips ? { chips: d.chips } : {}),
        ...(d.people ? { people: d.people } : {}),
        ...("email" in d ? { email: d.email } : {}),
        ...(d.candidates ? { candidates: d.candidates } : {}),
        ...("withdrawn" in d ? { withdrawn: d.withdrawn } : {}),
        ...("withdrawn_signed" in d ? { withdrawn_signed: d.withdrawn_signed } : {}),
    };
}
