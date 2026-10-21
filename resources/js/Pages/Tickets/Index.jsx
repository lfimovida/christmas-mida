import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import NewTicketModal from "@/Components/Tickets/NewTicketModal";
import PrimaryButton from "@/Components/PrimaryButton";
import TicketStatusBadge from "@/Components/Tickets/TicketStatusBadge";
import { formatTicketDate } from "@/lib/tickets";
import { Head, Link } from "@inertiajs/react";
import { useState } from "react";

// LF-100391 — «Os meus tickets»: só os do próprio (o controlador filtra).
export default function TicketsIndex({ auth, tickets, canManage = false }) {
    const [showNew, setShowNew] = useState(false);
    const items = tickets?.data ?? [];

    return (
        <>
            <Head title="Os meus tickets" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4 mb-6">
                            <div>
                                <h1 className="text-3xl font-bold text-primary mb-1">Os meus tickets</h1>
                                <p className="text-neutral-700">
                                    Problemas, dúvidas e pedidos que enviou à equipa, com o estado e as respostas.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-3">
                                {canManage && (
                                    <Link
                                        href={route("admin.tickets.index")}
                                        className="text-sm font-semibold text-accent hover:underline"
                                    >
                                        Todos os tickets
                                    </Link>
                                )}
                                <PrimaryButton type="button" onClick={() => setShowNew(true)}>
                                    Novo ticket
                                </PrimaryButton>
                            </div>
                        </div>

                        {items.length === 0 ? (
                            <div className="bg-white rounded-lg shadow-sm p-8 text-center text-neutral-700">
                                Ainda não abriu nenhum ticket.
                            </div>
                        ) : (
                            <ul className="bg-white rounded-lg shadow-sm divide-y divide-neutral-50" aria-label="Os meus tickets">
                                {items.map((t) => (
                                    <li key={t.id}>
                                        <Link
                                            href={route("tickets.show", t.id)}
                                            className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4 px-4 py-4 hover:bg-neutral-50"
                                        >
                                            <span className="text-xs font-mono text-neutral-600 sm:w-20 shrink-0">{t.reference}</span>
                                            <span className="flex-1 min-w-0">
                                                <span className="block font-semibold text-neutral-900 truncate">{t.title}</span>
                                                <span className="block text-xs text-neutral-600">
                                                    {t.category_label} · atualizado {formatTicketDate(t.updated_at)}
                                                </span>
                                            </span>
                                            <TicketStatusBadge status={t.status} label={t.status_label} />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}

                        {tickets?.links && tickets.last_page > 1 && (
                            <nav className="flex flex-wrap gap-2 mt-6" aria-label="Paginação">
                                {tickets.links.map((link, i) => (
                                    <Link
                                        key={i}
                                        href={link.url || "#"}
                                        preserveScroll
                                        className={`px-3 py-1 rounded-lg text-sm ${link.active ? "bg-accent text-white" : "bg-white text-neutral-800"} ${!link.url ? "opacity-50 pointer-events-none" : ""}`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </nav>
                        )}
                    </div>
                </div>
                <NewTicketModal show={showNew} onClose={() => setShowNew(false)} />
            </AuthenticatedLayout>
        </>
    );
}
