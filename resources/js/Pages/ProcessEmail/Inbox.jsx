import { useEffect, useId, useMemo, useRef, useState } from "react";
import * as DialogPrimitive from "@radix-ui/react-dialog";
import { X } from "lucide-react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import axios from "axios";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Dialog, DialogOverlay, DialogPortal } from "@/Components/ui/dialog";
import { useAskDialog } from "@/Components/AskDialog";
import { handleToast, toastFlash } from "@/Components/toast";
import ReconnectBanner from "@/Components/ProcessEmail/ReconnectBanner";
import AiSummary from "@/Components/ProcessEmail/AiSummary";
import Checkbox from "@/Components/Checkbox";
import { EMAIL_SUMMARY_LIMITS, emailSummaryPeriodError, ptShortDate } from "@/lib/emailAiSummary";
import { parseRecipients, invalidRecipients, splitQuoted } from "@/lib/processEmail";
import { FOLDERS, composeBody, composeDefaults, composeSubject, updatedAgo } from "@/lib/mailbox";

// LF-100454 — a caixa de email da gestora dentro da app: todos os emails da
// caixa ligada (entrada e enviados), pesquisa, leitura, responder / responder
// a todos / encaminhar / escrever pela caixa dela, e «Ligar a um processo»
// num email que não é de nenhum. A leitura da caixa é do scheduler (a cada
// poucos minutos): a página só mostra «atualizado há X» e recarrega a lista
// sozinha; «Atualizar agora» antecipa a vez da caixa.

const REFRESH_MS = 60 * 1000;

export const withSummaryVisit = (href, summaryVisit) => {
    if (!href || !summaryVisit) return href;
    const url = new URL(href, typeof window === "undefined" ? "http://localhost" : window.location.origin);
    url.searchParams.set("summary_visit", summaryVisit);
    return `${url.pathname}${url.search}${url.hash}`;
};

const firstError = (e, fallback) => {
    const errors = e?.response?.data?.errors;
    return (errors && Object.values(errors)[0]?.[0]) || e?.response?.data?.message || fallback;
};

function MailboxPanel({ mailbox, now }) {
    const [editing, setEditing] = useState(!mailbox.connected || !!mailbox.needs_reconnect);
    const [syncing, setSyncing] = useState(false);
    const form = useForm({ password: "" });

    const connect = (e) => {
        e.preventDefault();
        form.post(route("process-email.connect"), {
            preserveScroll: true,
            onSuccess: (page) => {
                form.reset("password");
                setEditing(false);
                toastFlash(page, "Caixa de email ligada.");
            },
            // A palavra-passe nunca fica no formulário depois de uma tentativa.
            onFinish: () => form.reset("password"),
        });
    };

    const disconnect = () => {
        if (!window.confirm("Desligar a caixa? A palavra-passe é apagada da plataforma e os emails que não estão ligados a um processo deixam de aparecer aqui. Os emails dos processos ficam.")) return;
        router.delete(route("process-email.disconnect"), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Caixa de email desligada."),
        });
    };

    const sync = () => {
        setSyncing(true);
        router.post(route("process-email.sync"), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "A caixa vai ser lida dentro de um minuto."),
            onError: (errors) => handleToast({ message: errors.sync || "Não foi possível pedir a leitura agora.", type: "error" }),
            onFinish: () => setSyncing(false),
        });
    };

    const failed = mailbox.status === "auth_failed";
    const ago = updatedAgo(mailbox.last_success_iso, now);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-5 shadow-sm mb-4">
            <h2 className="text-primary font-extrabold text-base sm:text-lg mb-1">A tua caixa de email</h2>
            {mailbox.connected ? (
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-neutral-700">
                    <strong className="break-all">{mailbox.email}</strong>
                    {failed ? (
                        <span className="font-bold text-red-700">deixou de aceitar a palavra-passe</span>
                    ) : (
                        <span className="text-xs text-neutral-500" data-testid="updated-ago">
                            {ago || "à espera da primeira leitura (até um minuto)"}
                            {mailbox.refresh_pending ? " · a ler a caixa…" : ""}
                            {mailbox.last_error && !failed ? ` · última tentativa falhou: ${mailbox.last_error}` : ""}
                        </span>
                    )}
                </div>
            ) : (
                <div className="text-sm text-neutral-700 space-y-1" data-testid="connect-screen">
                    <p>
                        Liga a tua caixa <strong>{mailbox.email}</strong> para veres, responderes e escreveres os teus emails aqui, na plataforma.
                    </p>
                    <p className="text-xs text-neutral-500">Só se faz uma vez: depois a caixa é lida sozinha de poucos em poucos minutos.</p>
                </div>
            )}

            {editing ? (
                <form onSubmit={connect} className="mt-3 max-w-md">
                    <label className="block text-xs font-bold text-neutral-700">
                        Palavra-passe do email ({mailbox.email})
                        <input
                            type="password"
                            autoComplete="off"
                            value={form.data.password}
                            onChange={(e) => form.setData("password", e.target.value)}
                            className="mt-1 block w-full rounded-lg border-neutral-200 text-sm"
                        />
                    </label>
                    {form.errors.password && <p className="mt-1 text-xs font-semibold text-red-700" role="alert">{form.errors.password}</p>}
                    <p className="mt-2 text-xs text-neutral-600">
                        A ligação é testada no servidor de email ({mailbox.imap_host}) antes de ser guardada. A palavra-passe fica cifrada e nunca volta a ser mostrada;
                        ao desligar, é apagada. Os emails com o token <strong>[LF-…]</strong> de um processo teu, e as respostas aos emails dos processos, ficam ligados
                        ao processo; os outros só tu os vês aqui.
                    </p>
                    <div className="mt-3 flex gap-2">
                        <button type="submit" disabled={form.processing || !form.data.password} className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                            {form.processing ? "A testar a ligação…" : mailbox.connected ? "Guardar a palavra-passe nova" : "Ligar a caixa"}
                        </button>
                        {mailbox.connected && (
                            <button type="button" onClick={() => setEditing(false)} className="px-5 py-2 rounded-lg border border-neutral-200 text-neutral-700 font-bold hover:bg-neutral-50 text-sm">Cancelar</button>
                        )}
                    </div>
                </form>
            ) : (
                <div className="mt-3 flex flex-wrap gap-2">
                    {!failed && (
                        <button type="button" onClick={sync} disabled={syncing} className="text-xs font-bold text-neutral-700 border border-neutral-200 rounded-full px-3 py-1.5 hover:bg-neutral-50 disabled:opacity-60">
                            {syncing ? "A pedir…" : "Atualizar agora"}
                        </button>
                    )}
                    <button type="button" onClick={() => setEditing(true)} className="text-xs font-bold text-neutral-700 border border-neutral-200 rounded-full px-3 py-1.5 hover:bg-neutral-50">
                        {failed ? "Voltar a ligar" : "Mudar a palavra-passe"}
                    </button>
                    <button type="button" onClick={disconnect} className="text-xs font-bold text-red-700 border border-red-200 rounded-full px-3 py-1.5 hover:bg-red-50">
                        Desligar
                    </button>
                </div>
            )}
        </div>
    );
}

function Toolbar({ filters, onCompose, canCompose, summaryVisit = null }) {
    const [q, setQ] = useState(filters.q || "");
    const [since, setSince] = useState(filters.desde || "");
    const [until, setUntil] = useState(filters.ate || "");
    const search = (e) => {
        e.preventDefault();
        router.get(withSummaryVisit(route("process-email.inbox"), summaryVisit), { pasta: filters.pasta, q: q || undefined, desde: since || undefined, ate: until || undefined }, { preserveState: true, preserveScroll: true });
    };
    const markAllRead = () => router.post(route("process-email.read-all"), {}, {
        preserveScroll: true,
        onSuccess: (page) => toastFlash(page, "Emails marcados como lidos."),
    });

    return (
        <div className="mb-3 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <nav className="flex flex-wrap gap-1.5 text-sm" aria-label="Pastas">
                    {FOLDERS.map((f) => (
                        <Link
                            key={f.key}
                            href={route("process-email.inbox", { pasta: f.key, q: filters.q || undefined })}
                            preserveState
                            className={`rounded-full px-3 py-1 font-bold ${filters.pasta === f.key ? "bg-primary text-white" : "border border-neutral-300 text-neutral-600"}`}
                        >
                            {f.label}
                        </Link>
                    ))}
                </nav>
                <div className="flex gap-2">
                    <button type="button" onClick={markAllRead} className="text-xs font-bold text-neutral-600 border border-neutral-300 rounded-full px-3 py-1.5 hover:bg-neutral-50">
                        Marcar tudo como lido
                    </button>
                    <button type="button" onClick={onCompose} disabled={!canCompose} className="bg-primary text-white px-4 py-1.5 rounded-full text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                        Escrever
                    </button>
                </div>
            </div>
            <form onSubmit={search} role="search" className="flex flex-wrap gap-2">
                <input
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder="Pesquisar por assunto ou remetente"
                    className="block min-w-0 flex-1 rounded-lg border-neutral-300 text-sm"
                    aria-label="Pesquisar emails"
                />
                <label className="flex items-center gap-1 text-xs text-neutral-600">Desde
                    <input type="date" value={since} onChange={(e) => setSince(e.target.value)} className="rounded-lg border-neutral-300 text-sm" />
                </label>
                <label className="flex items-center gap-1 text-xs text-neutral-600">Até
                    <input type="date" value={until} onChange={(e) => setUntil(e.target.value)} className="rounded-lg border-neutral-300 text-sm" />
                </label>
                <button type="submit" className="px-4 rounded-lg border border-neutral-300 text-sm font-bold text-neutral-600 hover:bg-neutral-50">Pesquisar</button>
            </form>
            <p className="text-xs text-neutral-500" data-testid="search-scope">
                A pesquisa procura no assunto, no remetente e na data. O texto dos emails que não são de um processo não fica guardado na plataforma: é lido do teu servidor de email quando abres o email.
            </p>
        </div>
    );
}

function EmailList({ emails, filters, selectedId, summaryVisit = null }) {
    if (!emails.data.length) {
        return (
            <div className="bg-white rounded-2xl p-6 shadow-sm text-sm text-neutral-500" data-testid="empty-list">
                {filters.q || filters.desde || filters.ate ? "Nenhum email encontrado." : filters.pasta === "por_ler" ? "Não há emails por ler." : "Ainda não há emails nesta pasta."}
            </div>
        );
    }

    return (
        <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
            <ul className="divide-y divide-neutral-100" data-testid="email-list">
                {emails.data.map((e) => (
                    <li key={e.id}>
                        <Link
                            href={withSummaryVisit(route("process-email.inbox", { pasta: filters.pasta, q: filters.q || undefined, page: emails.current_page > 1 ? emails.current_page : undefined, email: e.id }), summaryVisit)}
                            preserveState
                            preserveScroll
                            className={`block px-3 sm:px-4 py-3 hover:bg-neutral-50 focus:bg-neutral-50 focus:outline-none ${selectedId === e.id ? "bg-amber-50" : ""}`}
                        >
                            <div className="flex items-baseline justify-between gap-2">
                                <span className={`truncate text-sm ${e.unread ? "font-extrabold text-neutral-900" : "font-semibold text-neutral-600"}`}>
                                    {e.unread && <span className="mr-1.5 inline-block h-2 w-2 rounded-full bg-accent" aria-label="por ler" />}
                                    {e.direction === "out" ? `Para: ${e.to.join(", ") || "—"}` : e.from}
                                </span>
                                <span className="shrink-0 text-xs text-neutral-500">{e.sent_label}</span>
                            </div>
                            <p className={`truncate text-sm ${e.unread ? "font-bold text-neutral-900" : "text-neutral-800"}`}>{e.subject || "(sem assunto)"}</p>
                            <div className="flex flex-wrap items-center gap-1.5">
                                {e.process && <span className="rounded-full bg-primary/10 px-1.5 py-0.5 text-[11px] font-bold text-primary">Processo {e.process.number}</span>}
                                {!e.process && e.suggested && <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] font-bold text-amber-900" data-testid="suggested-badge">Sugestão de processo</span>}
                                {e.has_attachments && <span className="text-[11px] text-neutral-500" aria-label="tem anexos">📎{e.attachments_count > 0 ? ` ${e.attachments_count}` : ""}</span>}
                                {e.snippet && <span className="truncate text-xs text-neutral-500">{e.snippet}</span>}
                            </div>
                        </Link>
                    </li>
                ))}
            </ul>
            {emails.last_page > 1 && (
                <div className="flex items-center justify-between border-t border-neutral-100 px-4 py-2 text-sm">
                    {emails.prev_url ? <Link href={withSummaryVisit(emails.prev_url, summaryVisit)} preserveState className="font-bold text-primary">← Anteriores</Link> : <span />}
                    <span className="text-xs text-neutral-500">Página {emails.current_page} de {emails.last_page} · {emails.total} emails</span>
                    {emails.next_url ? <Link href={withSummaryVisit(emails.next_url, summaryVisit)} preserveState className="font-bold text-primary">Seguintes →</Link> : <span />}
                </div>
            )}
        </div>
    );
}

function LinkToProcess({ email }) {
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState("");
    const [results, setResults] = useState(null);
    const [busy, setBusy] = useState(false);

    const search = async (e) => {
        e?.preventDefault();
        setBusy(true);
        try {
            const { data } = await axios.get(route("process-email.processes"), { params: { q } });
            setResults(data.processes || []);
        } catch (err) {
            handleToast({ message: firstError(err, "Não foi possível procurar os processos."), type: "error" });
        } finally {
            setBusy(false);
        }
    };

    const link = (process) => {
        if (!window.confirm(`Ligar este email ao processo ${process.number}? Passa a aparecer no processo, para quem o gere.`)) return;
        router.post(route("process-email.link", { emailId: email.id }), { proposal_id: process.id }, {
            preserveScroll: true,
            onSuccess: (page) => { setOpen(false); toastFlash(page, "Email ligado ao processo."); },
            onError: (errors) => handleToast({ message: errors.proposal_id || "Não foi possível ligar o email.", type: "error" }),
        });
    };

    if (!open) {
        return (
            <button type="button" onClick={() => { setOpen(true); search(); }} className="text-xs font-bold text-primary border border-primary/30 rounded-full px-3 py-1 hover:bg-primary/5" data-testid="link-to-process">
                Ligar a um processo
            </button>
        );
    }

    return (
        <div className="mt-2 rounded-lg border border-neutral-200 p-3" data-testid="process-picker">
            <form onSubmit={search} className="flex gap-2">
                <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Número do processo ou nome do titular" className="block w-full rounded-lg border-neutral-300 text-sm" aria-label="Procurar processo" autoFocus />
                <button type="submit" disabled={busy} className="px-3 rounded-lg border border-neutral-300 text-sm font-bold text-neutral-600 disabled:opacity-60">Procurar</button>
                <button type="button" onClick={() => setOpen(false)} className="px-3 rounded-lg text-sm text-neutral-500">Fechar</button>
            </form>
            {results && (
                results.length === 0 ? (
                    <p className="mt-2 text-xs text-neutral-500">Nenhum dos teus processos corresponde.</p>
                ) : (
                    <ul className="mt-2 max-h-56 overflow-y-auto divide-y divide-neutral-100">
                        {results.map((p) => (
                            <li key={p.id}>
                                <button type="button" onClick={() => link(p)} className="w-full text-left px-2 py-2 text-sm hover:bg-neutral-50">
                                    <span className="font-bold text-primary">Processo {p.number}</span>
                                    {p.holder ? ` — ${p.holder}` : ""}
                                    {p.stage ? <span className="ml-1 text-xs text-neutral-500">({p.stage})</span> : null}
                                </button>
                            </li>
                        ))}
                    </ul>
                )
            )}
        </div>
    );
}

// LF-100456 — a triagem acha que este email é de um processo dela. Só uma
// sugestão: ela confirma (o email é ligado, como em «Ligar a um processo») ou
// rejeita. Nunca liga sozinho.
export function SuggestedProcess({ email }) {
    const s = email.suggestion;
    const [busy, setBusy] = useState(false);
    if (!s) return null;
    const post = (name, confirmText) => {
        if (confirmText && !window.confirm(confirmText)) return;
        setBusy(true);
        router.post(route(name, { emailId: email.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, name.endsWith("confirm") ? "Email ligado ao processo." : "Sugestão rejeitada."),
            onError: (errors) => handleToast({ message: errors.suggestion || errors.proposal_id || "Não foi possível tratar a sugestão.", type: "error" }),
            onFinish: () => setBusy(false),
        });
    };
    return (
        <div className="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-950" data-testid="process-suggestion">
            <p>
                Parece do <strong>processo {s.number}</strong>{s.holder ? ` — ${s.holder}` : ""}
                <span className="text-xs text-amber-800"> ({s.reason}{s.confidence != null ? ` · ${s.confidence}%` : ""})</span>
            </p>
            <p className="text-[11px] text-amber-800">Sugestão automática: confirma só se for mesmo deste processo.</p>
            <div className="mt-2 flex flex-wrap gap-2">
                <button type="button" disabled={busy} onClick={() => post("process-email.suggestion.confirm", `Ligar este email ao processo ${s.number}? Passa a aparecer no processo, para quem o gere.`)} className="rounded-full bg-primary px-3 py-1 text-xs font-bold text-white disabled:opacity-60" data-testid="suggestion-confirm">É deste processo</button>
                <button type="button" disabled={busy} onClick={() => post("process-email.suggestion.reject", null)} className="rounded-full border border-amber-300 px-3 py-1 text-xs font-bold text-amber-900 disabled:opacity-60" data-testid="suggestion-reject">Não é</button>
            </div>
        </div>
    );
}

function UnlinkFromProcess({ email }) {
    const unlink = () => {
        if (!window.confirm("Desligar este email do processo? O texto e os anexos guardados no processo são apagados da plataforma; o email continua no teu servidor de email.")) return;
        router.post(route("process-email.unlink", { emailId: email.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Email desligado do processo."),
            onError: (errors) => handleToast({ message: errors.proposal_id || "Não foi possível desligar o email.", type: "error" }),
        });
    };
    return (
        <button type="button" onClick={unlink} className="mt-2 text-xs font-bold text-neutral-500 underline hover:text-neutral-700" data-testid="unlink-from-process">
            Desligar do processo
        </button>
    );
}

function EmailDetail({ email, send: pageSend, onCompose, backHref }) {
    // O servidor diz por onde a resposta a ESTE email sai (pelo processo ou
    // pela caixa) e se esse interruptor está ligado.
    const send = email.send || pageSend;
    const [showQuoted, setShowQuoted] = useState(false);
    const { own, quoted } = useMemo(() => splitQuoted(email.body), [email.body]);
    const refused = email.attachments.filter((a) => a.status !== "stored").length;
    const senderName = (email.from_name || "").trim();
    const senderEmail = (email.from_email || "").trim();
    const sender = senderEmail && invalidRecipients([senderEmail]).length === 0
        ? `${senderName ? `${senderName} ` : ""}<${senderEmail}>`
        : senderName || "Remetente desconhecido";

    return (
        <article className="bg-white rounded-2xl p-4 sm:p-5 shadow-sm" data-testid="email-detail">
            <Link href={backHref} preserveState className="md:hidden mb-2 inline-block text-sm font-bold text-primary">← Voltar à lista</Link>
            <h2 className="text-lg font-extrabold text-neutral-900 break-words">{email.subject || "(sem assunto)"}</h2>
            <dl className="mt-2 grid grid-cols-[auto,1fr] gap-x-2 gap-y-0.5 text-xs text-neutral-600">
                <dt className="font-bold">De</dt>
                <dd className="break-all">{email.direction === "out" ? `Tu (${send.from || ""})` : sender}</dd>
                <dt className="font-bold">Para</dt>
                <dd className="break-all">{email.to_emails.join(", ") || "Destinatário não disponível"}</dd>
                {email.cc_emails.length > 0 && (<><dt className="font-bold">Cc</dt><dd className="break-all">{email.cc_emails.join(", ")}</dd></>)}
                <dt className="font-bold">Data</dt>
                <dd>{email.date_label}</dd>
            </dl>

            <div className="mt-3 flex flex-wrap items-center gap-2">
                {email.process ? (
                    <a href={email.process.url} className="rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary hover:underline" data-testid="process-link">
                        Processo {email.process.number} — abrir
                    </a>
                ) : email.can_link ? (
                    <LinkToProcess email={email} />
                ) : email.live ? null : (
                    <span className="text-xs text-neutral-500">Ligado a um processo que já não geres.</span>
                )}
            </div>

            {!email.process && email.can_link && <SuggestedProcess email={email} />}
            {email.can_unlink && <UnlinkFromProcess email={email} />}
            {email.live && !email.live_error && <p className="mt-2 text-[11px] text-neutral-500">Lido agora do teu servidor de email (não fica guardado na plataforma).</p>}
            {email.live_error && <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs font-semibold text-red-800" role="alert" data-testid="live-error">{email.live_error}</p>}
            {email.truncated && <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">Email grande de mais: guardado só com o cabeçalho. Abre-o no teu programa de email.</p>}

            <div className="mt-4 whitespace-pre-wrap break-words text-sm text-neutral-900">{own}</div>
            {quoted && (
                <div className="mt-2">
                    <button type="button" onClick={() => setShowQuoted((v) => !v)} className="text-xs font-bold text-neutral-500 hover:text-neutral-700">
                        {showQuoted ? "Esconder texto citado" : "Mostrar texto citado"}
                    </button>
                    {showQuoted && <div className="mt-1 whitespace-pre-wrap break-words border-l-2 border-neutral-200 pl-3 text-xs text-neutral-500">{quoted}</div>}
                </div>
            )}

            {email.attachments.length > 0 && (
                <ul className="mt-4 space-y-1 text-sm" aria-label="Anexos">
                    {email.attachments.map((a) => (
                        <li key={a.id} className="flex flex-wrap items-center gap-2">
                            <span aria-hidden>📎</span>
                            {a.url ? (
                                <>
                                    <a href={a.url} target="_blank" rel="noopener noreferrer" className="font-semibold text-primary hover:underline break-all">{a.name}</a>
                                    <a href={a.download_url} className="text-xs text-neutral-500 hover:underline">descarregar</a>
                                </>
                            ) : (
                                <span className="text-neutral-600 break-all">{a.name} <span className="text-xs text-neutral-500">— {a.refusal || "não guardado"}</span></span>
                            )}
                            {a.size_label && <span className="text-xs text-neutral-500">{a.size_label}</span>}
                        </li>
                    ))}
                </ul>
            )}

            <div className="mt-5 flex flex-wrap gap-2 border-t border-neutral-100 pt-3">
                {email.can_reply && send.allowed ? (
                    <>
                        <button type="button" onClick={() => onCompose("reply")} className="bg-primary text-white px-4 py-1.5 rounded-full text-sm font-bold hover:bg-primary/90">Responder</button>
                        <button type="button" onClick={() => onCompose("reply_all")} className="px-4 py-1.5 rounded-full border border-neutral-300 text-sm font-bold text-neutral-700 hover:bg-neutral-50">Responder a todos</button>
                        <button type="button" onClick={() => onCompose("forward")} className="px-4 py-1.5 rounded-full border border-neutral-300 text-sm font-bold text-neutral-700 hover:bg-neutral-50">Encaminhar</button>
                        {refused > 0 && <span className="self-center text-xs text-neutral-500">Ao encaminhar, só seguem os anexos guardados (PDF/JPG/PNG).</span>}
                    </>
                ) : (
                    <p className="text-xs text-neutral-500">{send.reason || "Não é possível responder a este email."}</p>
                )}
            </div>
        </article>
    );
}

// LF-101049 — o compositor é o diálogo da plataforma (Radix): Esc, clique
// fora e ✕ fecham, o Tab fica preso no diálogo e o foco volta ao botão que o
// abriu. Com texto escrito, fechar pergunta «Descartar o email?» primeiro.
// Nos telemóveis (< 640 px) continua a ser uma folha que sobe do fundo.
// Com o aviso de cookies aberto: a folha sobe acima dele e a altura máxima
// desconta o aviso (o topo nunca sai do ecrã); a partir de sm: o diálogo
// centra-se na faixa ACIMA do aviso, não na janela inteira.
export const composerIsDirty = (initial, current) =>
    current.to !== initial.to
    || current.cc !== initial.cc
    || current.subject.trim() !== ""
    || current.body !== initial.body;

export const DISCARD_DRAFT_QUESTION = {
    title: "Descartar o email?",
    message: "O que escreveste neste email perde-se.",
    confirmLabel: "Descartar",
    cancelLabel: "Continuar a escrever",
    tone: "danger",
};

// Sem rascunho fecha logo; com rascunho só fecha se ela confirmar.
export async function closeComposer({ dirty, ask, onClose }) {
    if (dirty && !(await ask(DISCARD_DRAFT_QUESTION))) return false;
    onClose();
    return true;
}

export function Composer({ mode, email, send, onClose }) {
    const [dirty, setDirty] = useState(false);
    const [ask, askDialog] = useAskDialog();
    const contentRef = useRef(null);
    // O compositor abre sem DialogTrigger, por isso o Radix não sabe a que
    // botão devolver o foco ao fechar (ia para o <body>). Guarda-se o que
    // tinha o foco no primeiro render («Escrever», «Responder»…) e volta-se lá.
    const [opener] = useState(() => (typeof document !== "undefined" ? document.activeElement : null));

    // Esc, o clique fora (onOpenChange do Radix), ✕ e «Cancelar» passam todos por aqui.
    const requestClose = () => closeComposer({ dirty, ask, onClose });

    return (
        <Dialog open onOpenChange={(open) => { if (!open) requestClose(); }}>
            <DialogPortal>
                <DialogOverlay />
                <DialogPrimitive.Content
                    ref={contentRef}
                    aria-describedby={undefined}
                    onOpenAutoFocus={(e) => {
                        const body = contentRef.current?.querySelector("textarea");
                        if (body) { e.preventDefault(); body.focus(); }
                    }}
                    onCloseAutoFocus={(e) => {
                        if (opener instanceof HTMLElement && opener.isConnected) { e.preventDefault(); opener.focus(); }
                    }}
                    className="lf-lift-above-cookies fixed inset-x-0 z-50 max-h-[95dvh] [html.lf-cookie-notice-open_&]:max-h-[calc(95dvh_-_var(--lf-cookie-notice-height,0px))] overflow-y-auto rounded-t-2xl bg-white p-4 shadow-lg focus:outline-none sm:left-1/2 sm:right-auto sm:w-[calc(100%-2rem)] sm:max-w-2xl sm:-translate-x-1/2 sm:translate-y-1/2 sm:[--lf-lift-base:calc((100vh_-_var(--lf-cookie-notice-height,0px))/2)] sm:rounded-2xl sm:p-5"
                >
                    <ComposerForm mode={mode} email={email} send={send} onCancel={requestClose} onSent={onClose} onDirtyChange={setDirty} titleAs={DialogPrimitive.Title} />
                    {askDialog}
                </DialogPrimitive.Content>
            </DialogPortal>
        </Dialog>
    );
}

const COMPOSER_TITLES = { new: "Novo email", reply: "Responder", reply_all: "Responder a todos", forward: "Encaminhar" };

export function ComposerForm({ mode, email, send, onCancel, onSent, onDirtyChange = () => {}, titleAs: TitleTag = "h2" }) {
    const [initial] = useState(() => {
        const defaults = composeDefaults(mode, email, send.from);
        return { to: defaults.to.join(", "), cc: defaults.cc.join(", "), body: composeBody(mode, email) };
    });
    const [to, setTo] = useState(initial.to);
    const [cc, setCc] = useState(initial.cc);
    const [subject, setSubject] = useState("");
    const [body, setBody] = useState(initial.body);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const title = COMPOSER_TITLES[mode];

    useEffect(() => {
        onDirtyChange(composerIsDirty(initial, { to, cc, subject, body }));
    }, [to, cc, subject, body]);

    const submit = async (e) => {
        e.preventDefault();
        const toList = parseRecipients(to);
        const ccList = parseRecipients(cc);
        const bad = invalidRecipients([...toList, ...ccList]);
        if (!toList.length) return setError("Indica pelo menos um destinatário.");
        if (bad.length) return setError(`Endereço inválido: ${bad.join(", ")}`);
        if (mode === "new" && !subject.trim()) return setError("Escreve o assunto.");
        setBusy(true);
        setError(null);
        try {
            const { data } = await axios.post(route("process-email.send"), {
                mode,
                email_id: email?.id ?? null,
                to: toList,
                cc: ccList,
                subject: mode === "new" ? subject : null,
                body,
            });
            handleToast({ message: data.message || "Email enviado.", type: "success" });
            onSent();
            router.reload({ only: ["emails", "selected", "unread"], preserveScroll: true });
        } catch (err) {
            setError(firstError(err, "Não foi possível enviar o email."));
        } finally {
            setBusy(false);
        }
    };

    return (
        <form onSubmit={submit} data-testid="composer">
            <div className="flex items-center justify-between gap-2">
                <TitleTag className="text-lg font-extrabold text-primary">{title}</TitleTag>
                <button type="button" onClick={onCancel} className="-mr-2 inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-neutral-700 hover:bg-neutral-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:h-8 sm:w-8" aria-label="Fechar">
                    <X className="h-4 w-4" aria-hidden="true" />
                </button>
            </div>
            <p className="mt-1 text-xs text-neutral-500">Sai da tua caixa <strong>{send.from}</strong>{email?.process ? `, no processo ${email.process.number} (com o token no assunto)` : ""}.</p>
            <label className="mt-3 block text-xs font-bold text-neutral-600">Para
                <input value={to} onChange={(e) => setTo(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-300 text-sm" placeholder="nome@exemplo.pt, outro@exemplo.pt" />
            </label>
            <label className="mt-2 block text-xs font-bold text-neutral-600">Cc
                <input value={cc} onChange={(e) => setCc(e.target.value)} className="mt-1 block w-full rounded-lg border-neutral-300 text-sm" />
            </label>
            {mode === "new" ? (
                <label className="mt-2 block text-xs font-bold text-neutral-600">Assunto
                    <input value={subject} onChange={(e) => setSubject(e.target.value)} maxLength={200} className="mt-1 block w-full rounded-lg border-neutral-300 text-sm" />
                </label>
            ) : (
                <p className="mt-2 text-xs text-neutral-600"><span className="font-bold">Assunto:</span> {composeSubject(mode, email)}</p>
            )}
            {mode === "forward" && email.attachments.some((a) => a.url) && (
                <p className="mt-2 text-xs text-neutral-600">Anexos: {email.attachments.filter((a) => a.url).map((a) => a.name).join(", ")}</p>
            )}
            <label className="mt-2 block text-xs font-bold text-neutral-600">Mensagem
                <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={12} className="mt-1 block w-full rounded-lg border-neutral-300 text-sm" />
            </label>
            {error && <p className="mt-2 text-xs font-semibold text-red-700" role="alert">{error}</p>}
            <div className="mt-3 flex justify-end gap-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 rounded-lg border border-neutral-300 text-sm font-bold text-neutral-600">Cancelar</button>
                <button type="submit" disabled={busy} className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60">{busy ? "A enviar…" : "Enviar"}</button>
            </div>
        </form>
    );
}

export default function Inbox({ auth, mailbox, emails, selected, filters, unread, send, aiEnabled = false, aiNotice = null, summaryPeriod = null, indexSince = null }) {
    const [composer, setComposer] = useState(null);
    const [now, setNow] = useState(() => Date.now());

    // O envelope do topo acompanha a página (abrir um email é lê-lo).
    useEffect(() => {
        window.dispatchEvent(new CustomEvent("process-email:unread", { detail: unread }));
    }, [unread]);

    // A caixa é lida pelo scheduler: a lista recarrega-se sozinha (sem mexer
    // num email a ser escrito), e «atualizado há X» acompanha o relógio.
    useEffect(() => {
        if (!mailbox.connected) return undefined;
        const timer = setInterval(() => {
            setNow(Date.now());
            if (document.visibilityState === "visible" && !composer) {
                router.reload({ only: ["emails", "mailbox", "unread"], preserveScroll: true, preserveState: true });
            }
        }, REFRESH_MS);
        return () => clearInterval(timer);
    }, [mailbox.connected, composer]);

    const backHref = route("process-email.inbox", { pasta: filters.pasta, q: filters.q || undefined });
    const summaryVisit = summaryPeriod?.snapshot || null;

    return (
        <>
            <Head title="Email" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-6 sm:py-8 px-4 sm:px-6 lg:px-8">
                    <div className="max-w-6xl mx-auto">
                        <h1 className="text-2xl sm:text-3xl font-bold text-primary mb-1">Email</h1>
                        <p className="text-sm text-neutral-600 mb-4">Os teus emails dentro da plataforma: recebidos e enviados, com os emails dos processos ligados a cada processo.</p>

                        <ReconnectBanner mailbox={mailbox} />
                        <MailboxPanel mailbox={mailbox} now={now} />

                        {aiEnabled && <MailboxSummary key={auth?.user?.id} period={summaryPeriod} userId={auth?.user?.id} notice={aiNotice} now={now} indexSince={indexSince} />}

                        {emails && (
                            <>
                                <Toolbar filters={filters} summaryVisit={summaryVisit} canCompose={send.allowed} onCompose={() => setComposer({ mode: "new", email: null })} />
                                {!send.allowed && send.reason && <p className="mb-3 text-xs text-neutral-500">{send.reason}</p>}
                                <div className="grid gap-4 md:grid-cols-5">
                                    <div className={`md:col-span-2 ${selected ? "hidden md:block" : ""}`}>
                                        <EmailList emails={emails} filters={filters} selectedId={selected?.id} summaryVisit={summaryVisit} />
                                    </div>
                                    <div className={`md:col-span-3 ${selected ? "" : "hidden md:block"}`}>
                                        {selected ? (
                                            <>
                                                <EmailDetail email={selected} send={send} backHref={withSummaryVisit(backHref, summaryVisit)} onCompose={(mode) => setComposer({ mode, email: selected })} />
                                                {aiEnabled && selected.can_summarize && <AiSummary userId={auth?.user?.id} payload={{ type: "single_email", source_type: "process_email", source_id: selected.id }} label="Resumir este email com a MIDA" className="mt-3" />}
                                            </>
                                        ) : (
                                            <div className="bg-white rounded-2xl p-6 shadow-sm text-sm text-neutral-500">Escolhe um email da lista para o leres.</div>
                                        )}
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                </div>
                {composer && <Composer key={`${composer.mode}-${composer.email?.id ?? "new"}`} mode={composer.mode} email={composer.email} send={composer.email?.send || send} onClose={() => setComposer(null)} />}
            </AuthenticatedLayout>
        </>
    );
}

export function MailboxSummary({ period: currentPeriod, userId = null, notice = null, now = Date.now(), indexSince = null }) {
    const period = currentPeriod;
    useEffect(() => {
        if (!period?.snapshot || typeof window === "undefined") return;
        const url = new URL(window.location.href);
        url.searchParams.set("summary_visit", period.snapshot);
        window.history.replaceState(window.history.state, "", url);
    }, [period]);
    const localDate = (value) => {
        const date = new Date(value);
        return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    };
    const rangeKey = userId == null ? null : `lf-email-manual-period:${userId}:${period?.from}:${period?.to}`;
    const [range, setRange] = useState(() => {
        if (rangeKey) try {
            const saved = JSON.parse(sessionStorage.getItem(rangeKey));
            if (typeof saved?.from === "string" && typeof saved?.to === "string") return saved;
        } catch (_) {}
        const end = new Date(period?.to || now).getTime();
        return { from: localDate(end - 24 * 60 * 60 * 1000), to: localDate(end) };
    });
    const { from, to } = range;
    useEffect(() => { if (rangeKey) try { sessionStorage.setItem(rangeKey, JSON.stringify(range)); } catch (_) {} }, [rangeKey, range]);
    const iso = (value) => value && Number.isFinite(new Date(value).getTime()) ? new Date(value).toISOString() : null;
    const validRange = !!iso(from) && !!iso(to) && new Date(from).getTime() < new Date(to).getTime();
    const rangeErrorId = useId();
    const rangeError = emailSummaryPeriodError(from, to, now);
    const rangeInvalid = !!rangeError;
    // LF-1551 — por omissão, todos os emails da caixa dela (ligados ou não); a
    // opção mantém o resumo antigo, só de emails de processos autorizados.
    const scopeKey = userId == null ? null : `lf-email-summary-scope:${userId}`;
    const [linkedOnly, setLinkedOnly] = useState(() => { if (scopeKey) try { return sessionStorage.getItem(scopeKey) === "linked"; } catch (_) {} return false; });
    useEffect(() => { if (scopeKey) try { sessionStorage.setItem(scopeKey, linkedOnly ? "linked" : "mailbox"); } catch (_) {} }, [scopeKey, linkedOnly]);
    const scope = linkedOnly ? "linked" : "mailbox";
    return <section className="mb-6 rounded-2xl bg-white p-4 shadow-sm sm:p-6" aria-label="Resumo da caixa de email">
        <h2 className="text-primary font-extrabold text-base sm:text-lg">Resumo da caixa de email</h2>
        {notice && <p className="mt-1 text-xs text-neutral-600">{notice}</p>}
        {/* #787 review MED-4 — «a caixa inteira» is the synced index, with the caps that apply. */}
        <p className="mt-1 text-xs text-neutral-600">{indexSince ? `Só entram os emails já sincronizados na plataforma (desde ${ptShortDate(indexSince)}).` : "Ainda não há emails sincronizados na plataforma."} Lê até {EMAIL_SUMMARY_LIMITS.perPeriod} emails por resumo; o texto de cada email é cortado a {EMAIL_SUMMARY_LIMITS.bodyChars} caracteres.</p>
        <div className="mt-4 grid min-w-0 gap-5 lg:grid-cols-2 lg:gap-6">
            <div className="min-w-0 rounded-2xl border border-neutral-200 bg-neutral-50 p-3 sm:p-4">
                <h3 className="text-sm font-bold text-primary">Desde a última visita</h3>
                <p className="mt-1 break-words text-xs leading-relaxed text-neutral-600">{period?.from ? `${new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(period.from))} → ${new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(period.to || new Date()))}` : "Ainda não existe uma visita anterior. Escolhe um período para criar o primeiro resumo."}</p>
                <AiSummary userId={userId} payload={{ type: "period", scope, from: period?.from || null, to: period?.to || null }} label="Resumir desde a última visita" disabled={!period?.from || new Date(period.from).getTime() >= new Date(period.to).getTime()} className="[&_button]:w-full sm:[&_button]:w-auto" />
            </div>
            <div className="min-w-0 p-3 sm:p-4">
                <h3 className="text-sm font-bold text-primary">Outro período</h3>
                <div className="mt-2 grid min-w-0 gap-3 sm:grid-cols-2">
                    <label className="min-w-0 text-xs font-semibold text-neutral-600">Desde<input type="datetime-local" value={from} onChange={e => setRange(previous => ({ ...previous, from: e.target.value }))} aria-invalid={rangeInvalid || undefined} aria-describedby={rangeInvalid ? rangeErrorId : undefined} className="mt-1 block min-w-0 w-full max-w-full rounded-lg border-neutral-300 text-sm" /></label>
                    <label className="min-w-0 text-xs font-semibold text-neutral-600">Até<input type="datetime-local" value={to} onChange={e => setRange(previous => ({ ...previous, to: e.target.value }))} aria-invalid={rangeInvalid || undefined} aria-describedby={rangeInvalid ? rangeErrorId : undefined} className="mt-1 block min-w-0 w-full max-w-full rounded-lg border-neutral-300 text-sm" /></label>
                </div>
                {rangeInvalid && <p id={rangeErrorId} role="alert" className="mt-2 text-xs text-red-800">{rangeError}</p>}
                <AiSummary userId={userId} payload={{ type: "period", scope, from: iso(from), to: iso(to) }} label="Resumir período" disabled={!from || !to || !validRange || rangeInvalid} className="[&_button]:w-full sm:[&_button]:w-auto" />
            </div>
        </div>
        <label className="mt-4 flex w-fit items-center gap-2 text-xs font-semibold text-neutral-700"><Checkbox checked={linkedOnly} onChange={e => setLinkedOnly(e.target.checked)} />Só emails ligados a processos</label>
        <details className="mt-4 border-t border-neutral-100 pt-3 text-[11px] text-neutral-600"><summary className="w-fit cursor-pointer rounded-lg font-semibold">O que é incluído no resumo?</summary><p className="mt-2">Por omissão, todos os emails da tua caixa no período, recebidos e enviados, ligados ou não a um processo; o texto dos emails sem processo é lido do servidor de email no momento e não fica guardado. Com «Só emails ligados a processos», são usados os emails de processos autorizados e os envios elegíveis da plataforma. Os anexos ficam fora. Os períodos grandes são resumidos por partes.</p></details>
    </section>;
}

// Para os testes de render (tests/js/mailboxInbox.test.mjs): o compositor só
// aparece depois de um clique, que um render estático não faz.
export { EmailDetail, MailboxPanel };
