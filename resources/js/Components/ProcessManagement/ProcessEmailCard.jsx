import { useCallback, useEffect, useRef, useState } from "react";
import axios from "axios";
import { FaChevronDown, FaEnvelope, FaPaperclip, FaReply } from "react-icons/fa";
import Modal from "@/Components/Modal";
import { handleToast } from "@/Components/toast";
import AiSummary from "@/Components/ProcessEmail/AiSummary";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import {
    splitQuoted,
    parseRecipients,
    invalidRecipients,
    replyRecipients,
    replySubjectPreview,
    groupByDay,
    dayLabel,
} from "@/lib/processEmail";
import { useHolderNouns } from "@/lib/holderNouns";
import { EMAIL_SUMMARY_LIMITS, EMAIL_SUMMARY_NOTICE } from "@/lib/emailAiSummary";

// LF-100372 + LF-100393 — o email do processo, nos dois sentidos.
//
// Os emails lidos na caixa @lfimovida.pt da gestora (com o token [LF-n] no
// assunto, ou resposta a um email nosso), os que ela escreveu, e os envios
// automáticos da plataforma aos bancos, por ordem, agrupados por dia. O texto
// é desenhado como TEXTO (whitespace-pre-wrap): o HTML de um email nunca chega
// aqui. O servidor volta a verificar tudo o que este cartão deixa fazer.

const errorMessage = (e, fallback) => {
    const errors = e?.response?.data?.errors;
    if (errors) {
        const first = Object.values(errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    return e?.response?.data?.message || fallback;
};

export function EmailBody({ text }) {
    const [showQuoted, setShowQuoted] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const { own, quoted } = splitQuoted(text);
    const long = own.length > 900;
    const visible = long && !expanded ? own.slice(0, 900) + "…" : own;

    return (
        <div className="text-sm text-neutral-900">
            {visible ? (
                <p className="whitespace-pre-wrap break-words">{visible}</p>
            ) : (
                <p className="italic text-neutral-600">Sem texto.</p>
            )}
            {long && (
                <button type="button" onClick={() => setExpanded((v) => !v)} className="mt-1 text-xs font-semibold text-primary hover:underline">
                    {expanded ? "Mostrar menos" : "Ver o texto todo"}
                </button>
            )}
            {quoted && (
                <div className="mt-1">
                    <button type="button" onClick={() => setShowQuoted((v) => !v)} className="text-xs font-semibold text-neutral-600 hover:underline">
                        {showQuoted ? "Esconder o texto citado" : "Mostrar o texto citado"}
                    </button>
                    {showQuoted && (
                        <p className="mt-1 whitespace-pre-wrap break-words border-l-2 border-neutral-200 pl-2 text-xs text-neutral-600">{quoted}</p>
                    )}
                </div>
            )}
        </div>
    );
}

export function AttachmentChip({ attachment, onSave }) {
    return (
        <div className="flex flex-wrap items-center gap-2 rounded-lg border border-neutral-100 bg-white px-2 py-1 text-xs">
            <FaPaperclip className="text-neutral-600" aria-hidden="true" />
            <span className="font-semibold text-neutral-800 break-all">{attachment.name}</span>
            {attachment.size_label && <span className="text-neutral-600">{attachment.size_label}</span>}
            {attachment.url && (
                <>
                    <a href={attachment.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center min-h-[32px] sm:min-h-0 font-bold text-primary hover:underline">Abrir</a>
                    <a href={attachment.download_url} className="inline-flex items-center min-h-[32px] sm:min-h-0 font-bold text-primary hover:underline">Descarregar</a>
                </>
            )}
            {attachment.saved_document_id ? (
                <span className="rounded-full bg-emerald-50 px-2 py-0.5 font-bold text-emerald-700">Guardado nos documentos</span>
            ) : attachment.can_save ? (
                <button type="button" onClick={() => onSave(attachment)} className="inline-flex items-center min-h-[32px] sm:min-h-0 rounded-full border border-neutral-200 px-2 py-0.5 font-bold text-neutral-700 hover:bg-neutral-50">
                    Guardar como documento
                </button>
            ) : null}
            {attachment.status === "refused" && (
                <span className="text-amber-700">Não guardado na plataforma: {attachment.refusal}</span>
            )}
            {attachment.status === "purged" && <span className="text-neutral-600">Removido (retirada de consentimento)</span>}
        </div>
    );
}

function EmailItem({ item, canReply, onReply, onSave, highlighted = false, aiEnabled = false }) {
    if (item.kind === "platform") {
        return (
            <div className="flex justify-end">
                <div className="max-w-[92%] sm:max-w-[80%] rounded-2xl border border-dashed border-neutral-200 bg-neutral-50 px-3 py-2">
                    <p className="text-xs font-bold text-neutral-600">
                        {item.client_email
                            ? `Email ao cliente enviado do processo${item.recipient_label ? ` a ${item.recipient_label}` : ""}${item.attachments_count ? ` · ${item.attachments_count} ${item.attachments_count === 1 ? "anexo" : "anexos"}` : ""}`
                            : item.note
                            ? `Nota enviada por email${item.recipient_label ? ` a ${item.recipient_label}` : ""}`
                            : item.daily_reminder ? "Lembrete automático" : "Enviado pela plataforma"}
                        {item.bank_name ? ` ao ${item.bank_name}` : ""} · {item.sent_at}
                    </p>
                    {item.subject && <p className="text-sm font-semibold text-neutral-800 break-words">{item.subject}</p>}
                    {item.body && <p className="text-xs text-neutral-600 whitespace-pre-wrap break-words line-clamp-4">{item.body}</p>}
                    {aiEnabled && !item.purged && <AiSummary payload={{ type: "single_email", source_type: "proposal_email_log", source_id: Number(String(item.id).replace(/^log-/, "")) }} label="Resumir com a MIDA" />}
                </div>
            </div>
        );
    }

    const inbound = item.direction === "in";
    const who = inbound ? (item.from_name ? `${item.from_name} <${item.from_email}>` : item.from_email) : "Enviado por email";

    return (
        <div id={`email-${item.id}`} className={`flex scroll-mt-24 ${inbound ? "justify-start" : "justify-end"}`}>
            <div className={`max-w-[92%] sm:max-w-[80%] rounded-2xl px-3 py-2 transition-shadow duration-500 ${inbound ? "bg-neutral-50" : "bg-blue-50"} ${highlighted ? "ring-2 ring-accent shadow-lg" : ""}`}>
                <p className="text-xs font-bold text-neutral-600 break-words">
                    {who}
                    {item.bank_name && <span className="ml-1 rounded-full bg-amber-100 px-1.5 py-0.5 text-amber-800">{item.bank_name}</span>}
                    <span className="font-normal"> · {item.sent_at}</span>
                </p>
                {!inbound && item.to?.length > 0 && (
                    <p className="text-xs text-neutral-600 break-words">Para: {item.to.join(", ")}{item.cc?.length ? ` · Cc: ${item.cc.join(", ")}` : ""}</p>
                )}
                {item.mailbox_of && <p className="text-xs text-neutral-600">Na caixa de {item.mailbox_of}</p>}
                {item.subject && <p className="text-sm font-semibold text-neutral-900 break-words">{item.subject}</p>}
                {item.purged ? (
                    <p className="text-sm italic text-neutral-600">Conteúdo removido (o titular retirou o consentimento).</p>
                ) : item.truncated ? (
                    <p className="text-sm italic text-neutral-600">Não foi possível trazer o texto desta mensagem para a plataforma — abre-a no teu programa de email.</p>
                ) : (
                    <EmailBody text={item.body} />
                )}
                {item.attachments?.length > 0 && (
                    <div className="mt-2 flex flex-col gap-1">
                        {item.attachments.map((a) => (
                            <AttachmentChip key={a.id} attachment={a} onSave={onSave} />
                        ))}
                    </div>
                )}
                <div className="mt-1 flex items-center justify-between gap-2">
                    <span className="text-xs text-neutral-600">
                        {item.matched_by === "reply" ? "Ligado por ser resposta a um email do processo" : item.matched_by === "token" ? "Ligado pelo token no assunto" : ""}
                    </span>
                    {canReply && item.can_reply && (
                        <button type="button" onClick={() => onReply(item)} className="inline-flex items-center gap-1 min-h-[32px] sm:min-h-0 text-xs font-bold text-primary hover:underline">
                            <FaReply aria-hidden="true" /> Responder
                        </button>
                    )}
                </div>
                {aiEnabled && item.kind === "email" && !item.purged && <AiSummary payload={{ type: "single_email", source_type: item.source_type || "process_email", source_id: item.id }} label="Resumir com a MIDA" />}
            </div>
        </div>
    );
}

export function Composer({ data, replyTo, initialTo = "", onCancel, onSent, proposalId }) {
    const mine = data?.mailbox?.email || "";
    const [to, setTo] = useState(replyTo ? replyRecipients(replyTo, mine).join(", ") : initialTo || "");
    const [cc, setCc] = useState("");
    const [subject, setSubject] = useState("");
    const [body, setBody] = useState("");
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);

    const send = async () => {
        const toList = parseRecipients(to);
        const ccList = parseRecipients(cc);
        const bad = invalidRecipients([...toList, ...ccList]);
        if (toList.length === 0) return setError("Indica pelo menos um destinatário.");
        if (bad.length) return setError(`Endereço inválido: ${bad.join(", ")}`);
        if (!replyTo && !subject.trim()) return setError("Escreve o assunto.");
        if (!body.trim()) return setError("Escreve a mensagem.");
        setSending(true);
        setError(null);
        try {
            const res = await axios.post(route("process.email.send", { id: proposalId }), {
                to: toList,
                cc: ccList,
                subject: replyTo ? null : subject,
                body,
                reply_to_id: replyTo ? replyTo.id : null,
            });
            handleToast({ message: res.data?.message || "Email enviado.", type: "success" });
            onSent();
        } catch (e) {
            setError(errorMessage(e, "Não foi possível enviar o email."));
        } finally {
            setSending(false);
        }
    };

    const addSuggestion = (email) => {
        const list = parseRecipients(to);
        if (!list.includes(email)) setTo([...list, email].join(", "));
    };

    return (
        <div className="mt-4 rounded-2xl border border-neutral-100 bg-neutral-50 p-3 sm:p-4">
            <p className="text-sm font-extrabold text-primary mb-2">{replyTo ? "Responder" : "Novo email"}</p>
            <p className="text-xs text-neutral-600 mb-3">
                Sai da tua caixa (<strong>{mine}</strong>). O assunto leva sempre <strong>{data?.token}</strong> — é o que liga a resposta a este processo.
            </p>
            <label className="block text-xs font-bold text-neutral-700">
                Para
                <input type="text" value={to} onChange={(e) => setTo(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" placeholder="gestor@banco.pt" />
            </label>
            {!replyTo && data?.suggested_recipients?.length > 0 && (
                <div className="mt-1 flex flex-wrap gap-1">
                    {data.suggested_recipients.map((r) => (
                        <button key={r.email} type="button" onClick={() => addSuggestion(r.email)} className="rounded-full border border-neutral-200 bg-white px-2 py-0.5 text-xs text-neutral-700 hover:bg-neutral-50" title={r.email}>
                            + {r.label}
                        </button>
                    ))}
                </div>
            )}
            <label className="mt-2 block text-xs font-bold text-neutral-700">
                Cc (opcional)
                <input type="text" value={cc} onChange={(e) => setCc(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
            </label>
            {replyTo ? (
                <p className="mt-2 text-xs text-neutral-700 break-words"><span className="font-bold">Assunto:</span> {replySubjectPreview(replyTo.subject, data?.token || "")}</p>
            ) : (
                <label className="mt-2 block text-xs font-bold text-neutral-700">
                    Assunto
                    <input type="text" value={subject} maxLength={200} onChange={(e) => setSubject(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
                </label>
            )}
            <label className="mt-2 block text-xs font-bold text-neutral-700">
                Mensagem
                <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={6} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm" />
            </label>
            {error && <p className="mt-2 text-xs font-semibold text-red-700" role="alert">{error}</p>}
            <div className="mt-3 flex flex-wrap justify-end gap-2">
                <button type="button" onClick={onCancel} disabled={sending} className="px-5 py-2 rounded-lg border border-neutral-200 text-neutral-700 font-bold hover:bg-neutral-50 text-sm">Cancelar</button>
                <button type="button" onClick={send} disabled={sending} className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                    {sending ? "A enviar…" : "Enviar"}
                </button>
            </div>
        </div>
    );
}

export function SaveDocumentModal({ attachment, data, proposalId, onClose, onSaved }) {
    const holderNouns = useHolderNouns();
    const categories = data?.document_categories || [];
    const holders = data?.holders || [];
    const [categoryId, setCategoryId] = useState("");
    const [holderId, setHolderId] = useState("");
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const category = categories.find((c) => String(c.id) === String(categoryId));

    const save = async () => {
        if (!category) return setError("Escolhe a categoria do documento.");
        if (category.is_per_holder && !holderId) return setError(`Escolhe o ${holderNouns.one} a quem pertence este documento.`);
        setSaving(true);
        setError(null);
        try {
            await axios.post(route("process.email.save-document", { id: proposalId, attachmentId: attachment.id }), {
                funding_required_document_id: Number(categoryId),
                holder_id: category.is_per_holder ? Number(holderId) : null,
            });
            handleToast({ message: "Anexo guardado nos documentos do processo.", type: "success" });
            onSaved();
        } catch (e) {
            setError(errorMessage(e, "Não foi possível guardar o anexo."));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal show={!!attachment} onClose={onClose} maxWidth="md">
            <div className="p-5">
                <h4 className="text-primary font-extrabold text-base mb-1">Guardar como documento do processo</h4>
                <p className="text-xs text-neutral-600 mb-4 break-all">{attachment?.name} — entra nos documentos do processo como carregado pela equipa, já validado. O anexo continua no email.</p>
                <label className="block text-xs font-bold text-neutral-700">
                    Categoria
                    <select value={categoryId} onChange={(e) => setCategoryId(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                        <option value="">Escolher…</option>
                        {categories.map((c) => (
                            <option key={c.id} value={c.id}>{c.title}</option>
                        ))}
                    </select>
                </label>
                {category?.is_per_holder && (
                    <label className="mt-3 block text-xs font-bold text-neutral-700">
                        {holderNouns.One}
                        <select value={holderId} onChange={(e) => setHolderId(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-200 text-sm">
                            <option value="">Escolher…</option>
                            {holders.map((h) => (
                                <option key={h.id} value={h.id}>{h.label}</option>
                            ))}
                        </select>
                    </label>
                )}
                {error && <p className="mt-3 text-xs font-semibold text-red-700" role="alert">{error}</p>}
                <div className="mt-5 flex justify-end gap-2">
                    <button type="button" onClick={onClose} className="px-5 py-2 rounded-lg border border-neutral-200 text-neutral-700 font-bold hover:bg-neutral-50 text-sm">Cancelar</button>
                    <button type="button" onClick={save} disabled={saving} className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                        {saving ? "A guardar…" : "Guardar"}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

// O resumo do dia da MIDA. Usado aqui e na timeline do processo (LF-100578);
// onDone recebe o resumo novo que o servidor devolveu.
export function DaySummary({ day, summary, aiEnabled, aiNotice, proposalId, onDone }) {
    const [loading, setLoading] = useState(false);
    // LF-1550 — a day with more than one batch is prepared after the response:
    // re-read the thread at 5 s, then backing off to 15 s.
    const pending = summary?.status === "pending";
    const polls = useRef(0);
    useEffect(() => {
        if (!pending) { polls.current = 0; return undefined; }
        const delay = Math.min(5000 + polls.current * 5000, 15000);
        const timer = setTimeout(() => { polls.current += 1; onDone(); }, delay);
        return () => clearTimeout(timer);
    }, [pending, summary, onDone]);

    const run = async () => {
        setLoading(true);
        try {
            const res = await axios.post(route("process.email.summarize", { id: proposalId }), { day });
            onDone(res?.data);
        } catch (e) {
            handleToast({ message: errorMessage(e, "Não foi possível resumir os emails."), type: "error" });
        } finally {
            setLoading(false);
        }
    };

    if (!summary && !aiEnabled) return null;

    const failed = summary?.status === "failed";
    const coverage = summary?.coverage || null;
    const progress = pending && Number(coverage?.progress?.batches) > 1 ? coverage.progress : null;
    const missing = Array.isArray(summary?.missing) ? summary.missing : [];
    const notRead = Number(coverage?.failed) > 0 ? Number(coverage.failed) : 0;
    // #787 review — past the daily cap (MED-1), saved before LF-1550 with the old limit (MED-3).
    const overLimit = Number(coverage?.over_limit) > 0 ? Number(coverage.over_limit) : 0;
    const legacy = !!coverage?.legacy;
    const completed = !!summary && !pending && !failed;
    // MED-2 — a batch the AI service failed: ask again with no new email.
    const retryPartial = completed && notRead > 0;
    const DayAction = failed ? PrimaryButton : SecondaryButton;
    const coverageLine = !coverage || !(Number(coverage.total) > 0) ? null
        : legacy ? `Resumo antigo: só foram analisados até ${coverage.selected} dos ${coverage.total} emails do dia (o limite de então). Resume de novo para os incluir todos.`
        : notRead === 0 && overLimit === 0 ? `${coverage.total} ${Number(coverage.total) === 1 ? "email analisado" : "emails analisados"}.`
        : `${coverage.selected} de ${coverage.total} emails analisados — ${[
            notRead > 0 ? `${notRead === 1 ? "1 email não foi analisado" : `${notRead} emails não foram analisados`} porque o serviço de IA falhou nessa parte do resumo` : null,
            overLimit > 0 ? `${overLimit === 1 ? "1 email ficou de fora" : `${overLimit} emails ficaram de fora`} pelo limite de ${EMAIL_SUMMARY_LIMITS.perDay} emails por resumo diário` : null,
        ].filter(Boolean).join("; ")}.`;

    return (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
            {(pending || failed) && summary?.previous && (
                <>
                    <p className="font-bold">Último resumo do dia da MIDA</p>
                    <p className="mt-1 font-semibold">{EMAIL_SUMMARY_NOTICE}</p>
                    <p className="mt-1 mb-1 whitespace-pre-wrap">{summary.previous}</p>
                </>
            )}
            {pending ? (
                <p role="status" className="font-semibold">A MIDA está a preparar o resumo…{progress ? ` (parte ${Math.min(Number(progress.done) + 1, Number(progress.batches))} de ${Number(progress.batches)})` : ""}</p>
            ) : failed ? (
                <p role="alert" className="font-semibold">Não foi possível gerar o resumo deste dia.</p>
            ) : summary ? (
                <>
                    <p className="font-bold">Resumo do dia da MIDA{summary.stale && !legacy ? " — há emails novos desde este resumo" : ""}</p>
                    <p className="mt-1 font-semibold">{EMAIL_SUMMARY_NOTICE}</p>
                    <p className="mt-1 whitespace-pre-wrap">{summary.text}</p>
                    {coverageLine && <p className="mt-1">{coverageLine}</p>}
                    {missing.length > 0 && <ul className="mt-1 list-disc pl-5">{missing.map((m, i) => <li key={i} className="break-words">{m.at ? `${m.at} — ` : ""}{m.subject || "(sem assunto)"}</li>)}</ul>}
                </>
            ) : null}
            {aiEnabled && !pending && (!summary || summary.stale || failed || retryPartial) && (<>
                {/* LF-100609 — the same button as «Resumir este email com a MIDA» (AiSummary), not a small link. */}
                <DayAction type="button" onClick={run} disabled={loading} loading={loading} loadingLabel="A resumir…" disableHoverScale title={aiNotice}
                    className={`${summary ? "mt-2" : ""} min-h-[32px] max-w-full text-xs whitespace-normal focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary`}>
                    {failed ? "Tentar novamente" : retryPartial && !summary.stale ? "Tentar de novo" : summary ? "Resumir de novo" : "Resumir os emails deste dia"}
                </DayAction>
                <p className="mt-1 text-[11px] text-amber-800">Resume até {EMAIL_SUMMARY_LIMITS.perDay} emails por dia; o texto de cada email é cortado a {EMAIL_SUMMARY_LIMITS.bodyChars} caracteres.</p>
            </>)}
        </div>
    );
}

export default function ProcessEmailCard({ proposalId, revision = null, onDocumentsChanged }) {
    const [data, setData] = useState(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState(null);
    const [composer, setComposer] = useState(null); // null | { replyTo }
    const [saving, setSaving] = useState(null);
    const [showAll, setShowAll] = useState(false);
    // Tab: "all" or the key of who the emails are with (client, bank:<name>, other).
    const [party, setParty] = useState("all");
    const [collapsed, setCollapsed] = useState(false);

    const load = useCallback(async () => {
        try {
            const res = await axios.get(route("process.email.thread", { id: proposalId }));
            setData(res.data);
            setLoadError(null);
            // Opening the thread marked its emails as read: tell the header envelope.
            if (typeof res.data?.unread === "number") {
                window.dispatchEvent(new CustomEvent("process-email:unread", { detail: res.data.unread }));
            }
        } catch (e) {
            setLoadError(errorMessage(e, "Não foi possível carregar os emails do processo."));
        } finally {
            setLoading(false);
        }
    }, [proposalId]);

    useEffect(() => {
        load();
    }, [load]);

    // The page changed on the server (a document deleted elsewhere, a new email
    // read from the mailbox): refresh the thread too, so «Guardar como
    // documento» / «Guardado nos documentos» never needs an F5.
    const seenRevision = useRef(revision);
    useEffect(() => {
        if (revision === seenRevision.current) return;
        seenRevision.current = revision;
        load();
    }, [revision, load]);

    // Arriving from «Email dos processos» with #email-<id>: show that email
    // (even if older than the last 15), scroll to it and highlight it briefly.
    const [highlightId, setHighlightId] = useState(null);
    const targetDone = useRef(false);
    useEffect(() => {
        if (!data || targetDone.current) return;
        const m = window.location.hash.match(/^#email-(\d+)$/);
        if (!m) return;
        targetDone.current = true;
        const id = Number(m[1]);
        const all = data.items || [];
        const index = all.findIndex((i) => i.kind === "email" && i.id === id);
        if (index === -1) return;
        setParty("all");
        if (index < all.length - 15) setShowAll(true);
        setHighlightId(id);
        requestAnimationFrame(() => document.getElementById(`email-${id}`)?.scrollIntoView({ behavior: "smooth", block: "center" }));
        setTimeout(() => setHighlightId(null), 4000);
    }, [data]);

    const allItems = data?.items || [];
    const parties = data?.parties || [];
    const activeParty = parties.find((p) => p.key === party) || null;
    const items = activeParty ? allItems.filter((i) => i.party === activeParty.key) : allItems;
    const visible = showAll ? items : items.slice(-15);
    const groups = groupByDay(visible);
    const canSend = !!data?.send?.allowed;

    return (
        <div id="email-do-processo" className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between gap-2 mb-3">
                <h3 className="text-primary font-extrabold text-base sm:text-lg flex items-center gap-2">
                    <FaEnvelope aria-hidden="true" /> Email do processo
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <>
                    {loading ? (
                        <p className="text-sm text-neutral-600">A carregar…</p>
                    ) : loadError ? (
                        <p className="text-sm text-red-700">{loadError}</p>
                    ) : (
                        <>
                            {data.mailbox.needs_reconnect && (
                                <div role="alert" className="mb-3 rounded-lg border-2 border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">
                                    <p className="font-extrabold">Volta a ligar a tua caixa de email</p>
                                    {data.mailbox.reconnect_reason && <p>{data.mailbox.reconnect_reason}</p>}
                                    <a href={route("process-email.inbox")} className="font-bold underline">Ligar de novo</a>
                                </div>
                            )}
                            <p className="text-xs text-neutral-600 mb-3">
                                {data.mailbox.connected ? (
                                    <>
                                        A tua caixa <strong>{data.mailbox.email}</strong>
                                        {data.mailbox.status === "auth_failed" ? (
                                            <span className="font-bold text-red-700"> deixou de aceitar a palavra-passe — </span>
                                        ) : data.mailbox.last_error ? (
                                            <span className="font-bold text-amber-700"> · a última leitura falhou ({data.mailbox.last_error}){data.mailbox.last_success_at ? `; a anterior foi ${data.mailbox.last_success_at}` : ""} · </span>
                                        ) : data.mailbox.last_success_at ? (
                                            <> · última leitura {data.mailbox.last_success_at} · </>
                                        ) : (
                                            <> · à espera da primeira leitura · </>
                                        )}
                                        <a href={route("process-email.inbox")} className="py-2 sm:py-0 font-bold text-primary hover:underline">gerir</a>
                                    </>
                                ) : (
                                    <>
                                        Ainda não ligaste a tua caixa de email.{" "}
                                        <a href={route("process-email.inbox")} className="py-2 sm:py-0 font-bold text-primary hover:underline">Ligar a caixa</a>
                                    </>
                                )}
                                {" "}Aqui entram os emails com <strong>{data.token}</strong> no assunto e as respostas aos emails do processo; o resto da tua caixa não.
                            </p>

                            {parties.length > 1 && (
                                <div className="mb-3 flex flex-wrap gap-2" role="tablist" aria-label="Com quem">
                                    {[{ key: "all", label: "Todos", count: allItems.length, new: parties.reduce((n, p) => n + p.new, 0) }, ...parties].map((p) => {
                                        const active = (activeParty?.key || "all") === p.key;
                                        return (
                                            <button
                                                key={p.key}
                                                type="button"
                                                role="tab"
                                                aria-selected={active}
                                                onClick={() => {
                                                    setParty(p.key);
                                                    setComposer(null);
                                                }}
                                                className={`inline-flex min-h-[32px] sm:min-h-0 items-center gap-1.5 rounded-full px-3 py-1 text-xs font-bold ${active ? "bg-primary text-white" : "border border-neutral-200 text-neutral-700 hover:bg-neutral-50"}`}
                                            >
                                                {p.label}
                                                <span className={active ? "text-white/80" : "text-neutral-600"}>{p.count}</span>
                                                {p.new > 0 && <span className="h-2 w-2 rounded-full bg-accent" aria-label="por ler" />}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            {items.length === 0 ? (
                                <p className="text-sm text-neutral-600">Ainda não há emails deste processo.</p>
                            ) : (
                                <>
                                    {items.length > 15 && (
                                        <button type="button" onClick={() => setShowAll((v) => !v)} className="mb-3 text-sm font-semibold text-primary hover:underline">
                                            {showAll ? "Mostrar só os mais recentes" : `Mostrar todos (${items.length})`}
                                        </button>
                                    )}
                                    <div className="space-y-4">
                                        {groups.map((g) => (
                                            <div key={g.day} className="space-y-2">
                                                <p className="text-center text-xs font-bold uppercase tracking-wide text-neutral-600">{dayLabel(g.day)}</p>
                                                {!activeParty && <DaySummary
                                                    day={g.day}
                                                    summary={data.summaries?.[g.day]}
                                                    aiEnabled={data.ai_enabled && g.items.some((i) => i.kind === "email")}
                                                    aiNotice={data.ai_notice}
                                                    proposalId={proposalId}
                                                    onDone={() => load()}
                                                />}
                                                {g.items.map((item) => (
                                                    <EmailItem
                                                        key={item.id}
                                                        item={item}
                                                        highlighted={item.kind === "email" && item.id === highlightId}
                                                        canReply={canSend}
                                                        onReply={(it) => setComposer({ replyTo: it })}
                                                        onSave={(a) => setSaving(a)}
                                                        aiEnabled={data.ai_enabled}
                                                    />
                                                ))}
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}

                            {composer ? (
                                <Composer
                                    key={composer.replyTo?.id || `new-${activeParty?.key || "all"}`}
                                    data={data}
                                    replyTo={composer.replyTo}
                                    initialTo={activeParty?.recipient || ""}
                                    proposalId={proposalId}
                                    onCancel={() => setComposer(null)}
                                    onSent={() => {
                                        setComposer(null);
                                        load();
                                    }}
                                />
                            ) : (
                                <div className="mt-4 border-t border-neutral-50 pt-4 flex flex-wrap items-center gap-3">
                                    <button
                                        type="button"
                                        onClick={() => setComposer({ replyTo: null })}
                                        disabled={!canSend}
                                        className="bg-primary text-white px-5 py-2 rounded-full text-sm font-bold hover:bg-primary/90 disabled:opacity-60"
                                    >
                                        {activeParty?.kind === "bank"
                                            ? `Novo email para o ${activeParty.label}`
                                            : activeParty?.kind === "client"
                                              ? "Novo email para o cliente"
                                              : "Novo email"}
                                    </button>
                                    {!canSend && data.send?.reason && <span className="text-xs text-neutral-600">{data.send.reason}</span>}
                                </div>
                            )}
                        </>
                    )}
                </>
            )}

            {saving && (
                <SaveDocumentModal
                    attachment={saving}
                    data={data}
                    proposalId={proposalId}
                    onClose={() => setSaving(null)}
                    onSaved={() => {
                        setSaving(null);
                        load();
                        onDocumentsChanged?.();
                    }}
                />
            )}
        </div>
    );
}
