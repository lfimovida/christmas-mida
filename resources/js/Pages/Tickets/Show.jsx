import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import TicketStatusBadge from "@/Components/Tickets/TicketStatusBadge";
import { toastFlash } from "@/Components/toast";
import { formatTicketDate, formatTicketFileSize } from "@/lib/tickets";
import { Head, Link, useForm } from "@inertiajs/react";

// LF-100391 — um ticket: a descrição, a conversa e, para quem gere os
// tickets, o estado, a atribuição e o contexto recolhido na abertura.
export default function TicketShow({ auth, ticket, comments = [], canManage = false, statuses = {}, managers = [] }) {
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
                                    {comments.length === 0 ? (
                                        <p className="text-sm text-neutral-600">Ainda sem respostas.</p>
                                    ) : (
                                        <ol className="space-y-4">
                                            {comments.map((c) => (
                                                <li key={c.id} className={`rounded-lg p-3 ${c.is_author ? "bg-neutral-50" : "bg-amber-50"}`}>
                                                    <p className="text-xs text-neutral-600 mb-1">
                                                        <span className="font-semibold text-neutral-800">{c.author_name || "—"}</span>
                                                        {" · "}{formatTicketDate(c.created_at)}
                                                    </p>
                                                    {c.status_to && (
                                                        <p className="text-sm text-neutral-800 italic">
                                                            Estado alterado{c.status_from ? ` de ${c.status_from}` : ""} para {c.status_to}.
                                                        </p>
                                                    )}
                                                    {c.body && <p className="whitespace-pre-wrap break-words text-neutral-900">{c.body}</p>}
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
