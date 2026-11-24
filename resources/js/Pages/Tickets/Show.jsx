import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import TicketStatusBadge from "@/Components/Tickets/TicketStatusBadge";
import TicketResponseCard from "@/Components/Tickets/TicketResponseCard";
import { toastFlash } from "@/Components/toast";
import { formatTicketDate, formatTicketFileSize } from "@/lib/tickets";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import ReactMarkdown from "react-markdown";
import remarkGfm from "remark-gfm"; import { midaLinkHref } from "@/lib/midaLinks";

const markdownComponents = {
    a: ({ href, children }) => {
        const safe = typeof href === "string" && !/[\u0000-\u0020\u007f\\]/.test(href)
            && /^(?:https?:\/\/|\/(?!\/)|#)/i.test(href);
        if (!safe) return <span>{children}</span>;
        const external = /^https?:\/\//i.test(href);
        return <a href={href} className="text-accent underline underline-offset-2" {...(external ? { target: "_blank", rel: "noopener noreferrer" } : {})}>{children}</a>;
    },
    img: () => null,
    p: ({ children }) => <p className="my-2 first:mt-0 last:mb-0 whitespace-pre-wrap leading-relaxed">{children}</p>,
    ul: ({ children }) => <ul className="list-disc pl-5 my-2 space-y-1">{children}</ul>,
    ol: ({ children }) => <ol className="list-decimal pl-5 my-2 space-y-1">{children}</ol>,
};

// LF-100391 — um ticket: a descrição, a conversa e, para quem gere os
// tickets, o estado, a atribuição e o contexto recolhido na abertura.
export default function TicketShow({ auth, ticket, comments = [], canManage = false, statuses = {}, managers = [], midaAutomation = null, midaPending = false }) {
    const reply = useForm({ body: "" });
    const [feedbackErrors, setFeedbackErrors] = useState({});
    const [feedbackProcessing, setFeedbackProcessing] = useState(false);
    const feedbackPending = useRef(false);
    useEffect(() => {
        if (!midaPending) return;
        const interval = setInterval(() => router.reload({
            only: ["ticket", "comments", "midaAutomation", "midaPending"],
        }), 5000);
        return () => clearInterval(interval);
    }, [ticket.id, auth.user.id, midaPending]);

    const submitFeedback = (commentId, value) => {
        if (feedbackPending.current) return;
        feedbackPending.current = true;
        // LF-100457 — explicit payload. With @inertiajs/react 1.2.0, useForm's submit is a
        // useCallback that keeps the transform of an earlier render, so
        // `feedback.transform(...)` followed by `feedback.post(...)` posted `{}`.
        setFeedbackErrors({});
        setFeedbackProcessing(true);
        router.post(route("tickets.mida-feedback", ticket.id), { comment_id: commentId, feedback: value }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Feedback registado."),
            onError: (errors) => setFeedbackErrors(errors),
            onFinish: () => { feedbackPending.current = false; setFeedbackProcessing(false); },
        });
    };
    const manage = useForm({
        status: ticket.status,
        assigned_to: ticket.assigned_to ?? "",
    });

    const submitReply = (e) => {
        e.preventDefault();
        reply.post(route("tickets.comment", ticket.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, "Resposta enviada.");
                reply.reset();
            },
        });
    };

    const submitManage = (e) => {
        e.preventDefault();
        // "" chega ao servidor como null (ConvertEmptyStringsToNull): «Ninguém».
        manage.patch(route("admin.tickets.update", ticket.id), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Ticket atualizado."),
        });
    };

    const canReply = canManage || !ticket.is_closed;
    // The author's verdict on the latest MIDA answer, for the managers' «Resposta» card.
    const authorFeedback = [...comments].reverse().find((c) => c.is_mida && c.feedback)?.feedback ?? null;
    // «Fechar ticket» / «Atribuir a mim»: the same PATCH as «Gerir»; one request per click,
    // even when two clicks land in the same tick.
    const [quickBusy, setQuickBusy] = useState(false);
    const quickPending = useRef(false);
    const quickManage = (data) => {
        if (quickPending.current) return;
        quickPending.current = true;
        setQuickBusy(true);
        router.patch(route("admin.tickets.update", ticket.id), data, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Ticket atualizado."),
            onFinish: () => { quickPending.current = false; setQuickBusy(false); },
        });
    };
    const fieldClass = "w-full rounded-lg border-neutral-200 focus:border-accent focus:ring-accent text-sm";

    return (
        <>
            <Head title={`Ticket ${ticket.reference}`} />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <Link
                            href={canManage && !ticket.is_own ? route("admin.tickets.index") : route("tickets.index")}
                            className="text-sm font-semibold text-accent hover:underline"
                        >
                            ← {canManage && !ticket.is_own ? "Todos os tickets" : "Os meus tickets"}
                        </Link>

                        <div className="mt-3 mb-6 flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                            <div className="min-w-0">
                                <p className="text-xs font-mono text-neutral-600">{ticket.reference} · {ticket.category_label}</p>
                                <h1 className="text-2xl sm:text-3xl font-bold text-primary break-words">{ticket.title}</h1>
                                <p className="text-sm text-neutral-600 mt-1">
                                    Aberto {formatTicketDate(ticket.created_at)}
                                    {canManage && ticket.author_name ? ` por ${ticket.author_name}` : ""}
                                </p>
                            </div>
                            <TicketStatusBadge status={ticket.status} label={ticket.status_label} />
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                            <div className="lg:col-span-2 space-y-6">
                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Descrição">
                                    <h2 className="text-sm font-bold uppercase text-neutral-600 mb-2">Descrição</h2>
                                    <p className="whitespace-pre-wrap break-words text-neutral-900">{ticket.description}</p>
                                    {ticket.process_reference && (
                                        <p className="text-sm text-neutral-700 mt-4">
                                            Processo indicado: <span className="font-semibold">{ticket.process_reference}</span>
                                        </p>
                                    )}
                                    {ticket.attachment && (
                                        <p className="text-sm mt-2">
                                            Anexo:{" "}
                                            <a href={ticket.attachment.url} target="_blank" rel="noopener noreferrer" className="font-semibold text-accent hover:underline break-all">
                                                {ticket.attachment.name}
                                            </a>{" "}
                                            <span className="text-neutral-600">{formatTicketFileSize(ticket.attachment.size)}</span>
                                        </p>
                                    )}
                                </section>


                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Conversa">
                                    <h2 className="text-sm font-bold uppercase text-neutral-600 mb-4">Conversa</h2>
                                    {midaPending && <p className="mb-3 text-sm text-neutral-600" role="status">A MIDA está a analisar o pedido…</p>}
                                    <InputError message={feedbackErrors.feedback || feedbackErrors.comment_id} />
                                    {comments.length === 0 ? (
                                        <p className="text-sm text-neutral-600">Ainda sem respostas.</p>
                                    ) : (
                                        <ol className="space-y-4">
                                            {comments.map((c) => (
                                                <li key={c.id} className={`rounded-lg p-3 ${c.is_author ? "bg-neutral-50" : c.is_mida ? "bg-surface-accent-subtle border border-line-subtle" : "bg-amber-50"}`}>
                                                    <p className="text-xs text-neutral-600 mb-1">
                                                        <span className="font-semibold text-neutral-800">{c.is_mida ? "MIDA" : (c.author_name || "—")}</span>
                                                        {" · "}{formatTicketDate(c.created_at)}
                                                        {c.is_mida && <span className="ml-2 rounded-lg bg-surface-accent-muted px-1.5 py-0.5 text-xs font-semibold text-fg-primary">Assistência automática MIDA</span>}
                                                    </p>
                                                    {c.status_to && (
                                                        <p className="text-sm text-neutral-800 italic">
                                                            Estado alterado{c.status_from ? ` de ${c.status_from}` : ""} para {c.status_to}.
                                                        </p>
                                                    )}
                                                    {c.body && <div className="break-words text-neutral-900">
                                                        <ReactMarkdown remarkPlugins={[remarkGfm]} skipHtml components={c.is_mida ? midaMarkdownComponents : markdownComponents}>{c.body}</ReactMarkdown>
                                                    </div>}
                                                    {["partial", "none"].includes(c.manual_coverage) && <p className="mt-2 text-sm"><span className="rounded-lg bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-900">{c.manual_coverage === "partial" ? "Parte desta resposta não vem do manual; baseia-se no conhecimento geral." : "Esta resposta não vem do manual; baseia-se no conhecimento geral."}</span></p>}
                                                    {c.sources?.length > 0 && <p className="mt-2 text-sm text-neutral-600">Fontes consultadas: {c.sources.map((source, index) => <span key={`${source.url}-${index}`}>{index > 0 && ", "}<Link href={source.url} className="font-semibold text-accent hover:underline">Manual — {source.title}</Link></span>)}</p>}
                                                    {canManage && c.is_mida && ["resolved", "unresolved"].includes(c.feedback) && (
                                                        <p className={`mt-2 text-sm font-semibold ${c.feedback === "resolved" ? "text-fg-positive" : "text-fg-caution"}`}>
                                                            {c.feedback === "resolved" ? "Autor: Resolvido" : "Autor: Não resolvido"}
                                                        </p>
                                                    )}
                                                    {c.can_feedback && <div className="mt-3 space-y-2">
                                                        <p className="text-sm font-semibold text-neutral-800">Esta resposta resolveu o problema?</p>
                                                        <div className="flex flex-wrap gap-2">
                                                            <PrimaryButton type="button" disabled={feedbackProcessing} onClick={() => submitFeedback(c.id, "resolved")}>Resolveu</PrimaryButton>
                                                            <PrimaryButton type="button" disabled={feedbackProcessing} onClick={() => submitFeedback(c.id, "unresolved")}>Não resolveu</PrimaryButton>
                                                        </div>
                                                    </div>}
                                                    {c.feedback && <p className="mt-2 text-sm text-neutral-600" role="status">{c.feedback === "resolved" ? "Indicou que esta resposta resolveu o problema." : "Indicou que não resolveu. A equipa de suporte vai continuar a análise."}</p>}
                                                </li>
                                            ))}
                                        </ol>
                                    )}

                                    {canReply ? (
                                        <form onSubmit={submitReply} className="mt-5 space-y-2" aria-label="Responder">
                                            <label htmlFor="ticket-reply" className="block text-sm font-semibold text-neutral-800">Responder</label>
                                            <textarea
                                                id="ticket-reply"
                                                rows={4}
                                                maxLength={10000}
                                                className={fieldClass}
                                                value={reply.data.body}
                                                onChange={(e) => reply.setData("body", e.target.value)}
                                                required
                                            />
                                            <InputError message={reply.errors.body} />
                                            <div className="flex justify-end">
                                                <PrimaryButton type="submit" disabled={reply.processing}>
                                                    {reply.processing ? "A enviar…" : "Enviar resposta"}
                                                </PrimaryButton>
                                            </div>
                                        </form>
                                    ) : (
                                        <p className="mt-5 text-sm text-neutral-700">
                                            Este ticket está fechado. Se o assunto continuar, abra um novo ticket.
                                        </p>
                                    )}
                                </section>
                            </div>

                            {canManage && (
                                <aside className="space-y-6">
                                    <TicketResponseCard
                                        automation={midaAutomation}
                                        authorFeedback={authorFeedback}
                                        ticket={ticket}
                                        userId={auth.user.id}
                                        managers={managers}
                                        busy={quickBusy}
                                        onClose={() => quickManage({ status: "fechado" })}
                                        onAssignMe={() => quickManage({ status: ticket.status, assigned_to: auth.user.id })}
                                    />
                                    <form onSubmit={submitManage} className="bg-white rounded-lg shadow-sm p-5 space-y-4" aria-label="Gerir ticket">
                                        <h2 className="text-sm font-bold uppercase text-neutral-600">Gerir</h2>
                                        <div>
                                            <label htmlFor="ticket-status" className="block text-sm font-semibold text-neutral-800 mb-1">Estado</label>
                                            <select
                                                id="ticket-status"
                                                className={fieldClass}
                                                value={manage.data.status}
                                                onChange={(e) => manage.setData("status", e.target.value)}
                                            >
                                                {Object.entries(statuses).map(([value, label]) => (
                                                    <option key={value} value={value}>{label}</option>
                                                ))}
                                            </select>
                                            <InputError message={manage.errors.status} />
                                        </div>
                                        <div>
                                            <label htmlFor="ticket-assignee" className="block text-sm font-semibold text-neutral-800 mb-1">Atribuído a</label>
                                            <select
                                                id="ticket-assignee"
                                                className={fieldClass}
                                                value={manage.data.assigned_to}
                                                onChange={(e) => manage.setData("assigned_to", e.target.value)}
                                            >
                                                <option value="">Ninguém</option>
                                                {managers.map((m) => (
                                                    <option key={m.id} value={m.id}>{m.name}</option>
                                                ))}
                                            </select>
                                            <InputError message={manage.errors.assigned_to} />
                                        </div>
                                        <PrimaryButton type="submit" disabled={manage.processing || !manage.isDirty} className="w-full">
                                            Guardar
                                        </PrimaryButton>
                                    </form>

                                    <section className="bg-white rounded-lg shadow-sm p-5 text-sm space-y-2" aria-label="Contexto">
                                        <h2 className="text-sm font-bold uppercase text-neutral-600">Contexto</h2>
                                        <p><span className="text-neutral-600">Autor:</span> {ticket.author_name || "—"}</p>
                                        {ticket.process_link && (
                                            <p>
                                                <span className="text-neutral-600">Processo:</span>{" "}
                                                {ticket.process_link.url ? (
                                                    <Link href={ticket.process_link.url} className="font-semibold text-accent hover:underline">
                                                        {ticket.process_link.label}
                                                    </Link>
                                                ) : ticket.process_link.label}
                                            </p>
                                        )}
                                        <details className="pt-2">
                                            <summary className="cursor-pointer font-semibold text-neutral-800">Detalhes técnicos</summary>
                                            <div className="mt-2 space-y-2">
                                                {ticket.page_url && (
                                                    <p className="break-all">
                                                        <span className="text-neutral-600">Página:</span>{" "}
                                                        <a href={ticket.page_url} className="text-accent hover:underline">{ticket.page_url}</a>
                                                    </p>
                                                )}
                                                {ticket.user_agent && (
                                                    <p className="break-words"><span className="text-neutral-600">Browser:</span> {ticket.user_agent}</p>
                                                )}
                                                <p>
                                                    <span className="text-neutral-600">ProjectsTasks:</span>{" "}
                                                    {ticket.projectstasks_task_id || "ainda sem card"}
                                                </p>
                                            </div>
                                        </details>
                                    </section>
                                </aside>
                            )}
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

/**
 * LF-100882 (t3z on #1221) — a MIDA comment is model text built from the ticket (third-party text):
 * a link planted there stays clickable for whoever reads the ticket. Only the destinations of
 * midaLinkHref keep a link; people's comments keep the rule above.
 */
const midaMarkdownComponents = {
    ...markdownComponents,
    a: ({ href, children }) => {
        const safe = midaLinkHref(href, typeof window !== "undefined" ? window.location.origin : null);
        if (!safe) return <span>{children}</span>;
        return <a href={safe} className="text-accent underline underline-offset-2" {...(/^https?:\/\//i.test(safe) ? { target: "_blank", rel: "noopener noreferrer" } : {})}>{children}</a>;
    },
};
