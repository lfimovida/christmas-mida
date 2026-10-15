import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import TicketStatusBadge from "@/Components/Tickets/TicketStatusBadge";
import MidaTicketSuggestion from "@/Components/Tickets/MidaTicketSuggestion";
import { toastFlash } from "@/Components/toast";
import { formatTicketDate, formatTicketFileSize } from "@/lib/tickets";
import { Head, Link, useForm } from "@inertiajs/react";

// LF-100391 — um ticket: a descrição, a conversa e, para quem gere os
// tickets, o estado, a atribuição e o contexto recolhido na abertura.
export default function TicketShow({ auth, ticket, comments = [], canManage = false, statuses = {}, managers = [], midaDraftsEnabled = false, midaSuggestion = null, midaAutomation = null }) {
    const reply = useForm({ body: "" });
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
    const automationState = ["queued", "answered", "escalated", "invalidated"].includes(midaAutomation?.state) ? midaAutomation.state : null;
    const automationLabel = { queued: "Análise MIDA pendente", answered: "Resposta MIDA", escalated: "Suporte humano necessário", invalidated: "Análise MIDA invalidada" }[automationState];
    const fieldClass = "w-full rounded-md border-gray-300 focus:border-accent focus:ring-accent text-sm";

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
                                <p className="text-xs font-mono text-gray-500">{ticket.reference} · {ticket.category_label}</p>
                                <h1 className="text-2xl sm:text-3xl font-bold text-primary break-words">{ticket.title}</h1>
                                <p className="text-sm text-gray-500 mt-1">
                                    Aberto {formatTicketDate(ticket.created_at)}
                                    {canManage && ticket.author_name ? ` por ${ticket.author_name}` : ""}
                                </p>
                            </div>
                            <TicketStatusBadge status={ticket.status} label={ticket.status_label} />
                        </div>

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                            <div className="lg:col-span-2 space-y-6">
                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Descrição">
                                    <h2 className="text-sm font-bold uppercase text-gray-500 mb-2">Descrição</h2>
                                    <p className="whitespace-pre-wrap break-words text-gray-900">{ticket.description}</p>
                                    {ticket.process_reference && (
                                        <p className="text-sm text-gray-600 mt-4">
                                            Processo indicado: <span className="font-semibold">{ticket.process_reference}</span>
                                        </p>
                                    )}
                                    {ticket.attachment && (
                                        <p className="text-sm mt-2">
                                            Anexo:{" "}
                                            <a href={ticket.attachment.url} target="_blank" rel="noopener noreferrer" className="font-semibold text-accent hover:underline break-all">
                                                {ticket.attachment.name}
                                            </a>{" "}
                                            <span className="text-gray-500">{formatTicketFileSize(ticket.attachment.size)}</span>
                                        </p>
                                    )}
                                </section>

                                {canManage && midaDraftsEnabled && <MidaTicketSuggestion key={`${auth.user.id}:${ticket.id}`} ticket={ticket} suggestion={midaSuggestion} />}

                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Conversa">
                                    <h2 className="text-sm font-bold uppercase text-gray-500 mb-4">Conversa</h2>
                                    {comments.length === 0 ? (
                                        <p className="text-sm text-gray-500">Ainda sem respostas.</p>
                                    ) : (
                                        <ol className="space-y-4">
                                            {comments.map((c) => (
                                                <li key={c.id} className={`rounded-md p-3 ${c.is_author ? "bg-gray-50" : "bg-amber-50"}`}>
                                                    <p className="text-xs text-gray-500 mb-1">
                                                        <span className="font-semibold text-gray-700">{c.is_mida ? "MIDA" : (c.author_name || "—")}</span>
                                                        {" · "}{formatTicketDate(c.created_at)}
                                                        {c.is_mida && <span className="ml-2 rounded bg-blue-100 px-1.5 py-0.5 text-xs font-semibold text-blue-800">Assistência automática MIDA</span>}
                                                    </p>
                                                    {c.status_to && (
                                                        <p className="text-sm text-gray-700 italic">
                                                            Estado alterado{c.status_from ? ` de ${c.status_from}` : ""} para {c.status_to}.
                                                        </p>
                                                    )}
                                                    {c.body && <p className="whitespace-pre-wrap break-words text-gray-900">{c.body}</p>}
                                                    {c.sources?.length > 0 && <p className="mt-2 text-sm text-gray-600">Fontes consultadas: {c.sources.map((source, index) => <span key={`${source.url}-${index}`}>{index > 0 && ", "}<Link href={source.url} className="font-semibold text-accent hover:underline">Manual — {source.title}</Link></span>)}</p>}
                                                </li>
                                            ))}
                                        </ol>
                                    )}

                                    {canReply ? (
                                        <form onSubmit={submitReply} className="mt-5 space-y-2" aria-label="Responder">
                                            <label htmlFor="ticket-reply" className="block text-sm font-semibold text-gray-700">Responder</label>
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
                                        <p className="mt-5 text-sm text-gray-600">
                                            Este ticket está fechado. Se o assunto continuar, abra um novo ticket.
                                        </p>
                                    )}
                                </section>
                            </div>

                            {canManage && (
                                <aside className="space-y-6">
                                    {automationState && (
                                        <section className={`rounded-lg shadow-sm p-5 space-y-2 ${automationState === "escalated" ? "bg-amber-50" : "bg-white"}`} aria-label="Estado da análise automática MIDA">
                                            <div className="flex items-start justify-between gap-2">
                                                <h2 className="text-sm font-bold uppercase text-gray-500">{automationLabel}</h2>
                                                {midaAutomation.completed_at && <span className="text-xs text-gray-500">{formatTicketDate(midaAutomation.completed_at)}</span>}
                                            </div>
                                            {midaAutomation.explanation && <p className="text-sm text-gray-700 whitespace-pre-wrap break-words">{midaAutomation.explanation}</p>}
                                        </section>
                                    )}
                                    <form onSubmit={submitManage} className="bg-white rounded-lg shadow-sm p-5 space-y-4" aria-label="Gerir ticket">
                                        <h2 className="text-sm font-bold uppercase text-gray-500">Gerir</h2>
                                        <div>
                                            <label htmlFor="ticket-status" className="block text-sm font-semibold text-gray-700 mb-1">Estado</label>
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
                                            <label htmlFor="ticket-assignee" className="block text-sm font-semibold text-gray-700 mb-1">Atribuído a</label>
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
                                        <h2 className="text-sm font-bold uppercase text-gray-500">Contexto</h2>
                                        <p><span className="text-gray-500">Autor:</span> {ticket.author_name || "—"}</p>
                                        {ticket.process_link && (
                                            <p>
                                                <span className="text-gray-500">Processo:</span>{" "}
                                                {ticket.process_link.url ? (
                                                    <Link href={ticket.process_link.url} className="font-semibold text-accent hover:underline">
                                                        {ticket.process_link.label}
                                                    </Link>
                                                ) : ticket.process_link.label}
                                            </p>
                                        )}
                                        <details className="pt-2">
                                            <summary className="cursor-pointer font-semibold text-gray-700">Detalhes técnicos</summary>
                                            <div className="mt-2 space-y-2">
                                                {ticket.page_url && (
                                                    <p className="break-all">
                                                        <span className="text-gray-500">Página:</span>{" "}
                                                        <a href={ticket.page_url} className="text-accent hover:underline">{ticket.page_url}</a>
                                                    </p>
                                                )}
                                                {ticket.user_agent && (
                                                    <p className="break-words"><span className="text-gray-500">Browser:</span> {ticket.user_agent}</p>
                                                )}
                                                <p>
                                                    <span className="text-gray-500">ProjectsTasks:</span>{" "}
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
