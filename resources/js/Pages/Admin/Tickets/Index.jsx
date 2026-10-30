import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TicketStatusBadge from "@/Components/Tickets/TicketStatusBadge";
import { formatTicketDate } from "@/lib/tickets";
import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";

// LF-100391 — todos os tickets, para quem os gere (SuperAdmin e CEO; a rota
// recusa os outros cargos).
export default function AdminTicketsIndex({ auth, tickets, filters = {}, categories = [], statuses = {}, managers = [], counts = {} }) {
    const [form, setForm] = useState({
        status: filters.status ?? "",
        category: filters.category ?? "",
        assigned: filters.assigned ?? "",
        search: filters.search ?? "",
    });
    const items = tickets?.data ?? [];

    const apply = (e, next = form) => {
        if (e) e.preventDefault();
        router.get(route("admin.tickets.index"), next, { preserveState: true, replace: true });
    };

    const set = (key) => (e) => {
        const next = { ...form, [key]: e.target.value };
        setForm(next);
        if (key !== "search") apply(null, next);
    };

    const fieldClass = "rounded-lg border-neutral-200 focus:border-accent focus:ring-accent text-sm";

    return (
        <>
            <Head title="Tickets" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10">
                    <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                        <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-6">
                            <div>
                                <h1 className="text-3xl font-bold text-primary mb-1">Tickets</h1>
                                <p className="text-neutral-700">Todos os tickets da plataforma.</p>
                            </div>
                            <p className="text-sm text-neutral-700">
                                {Object.entries(statuses).map(([value, label]) => `${label}: ${counts[value] ?? 0}`).join(" · ")}
                            </p>
                        </div>

                        <form onSubmit={apply} className="bg-white rounded-lg shadow-sm p-4 mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3" aria-label="Filtros">
                            <select aria-label="Estado" className={fieldClass} value={form.status} onChange={set("status")}>
                                <option value="">Todos os estados</option>
                                <option value="por_tratar">Por tratar (aberto ou em análise)</option>
                                {Object.entries(statuses).map(([value, label]) => (
                                    <option key={value} value={value}>{label}</option>
                                ))}
                            </select>
                            <select aria-label="Categoria" className={fieldClass} value={form.category} onChange={set("category")}>
                                <option value="">Todas as categorias</option>
                                {categories.map((c) => (
                                    <option key={c.value} value={c.value}>{c.label}</option>
                                ))}
                            </select>
                            <select aria-label="Atribuição" className={fieldClass} value={form.assigned} onChange={set("assigned")}>
                                <option value="">Qualquer atribuição</option>
                                <option value="me">Atribuídos a mim</option>
                                <option value="none">Sem atribuição</option>
                                {managers.map((m) => (
                                    <option key={m.id} value={String(m.id)}>{m.name}</option>
                                ))}
                            </select>
                            <input
                                type="search"
                                aria-label="Pesquisar"
                                placeholder="TK-12, título, autor, processo"
                                className={fieldClass}
                                value={form.search}
                                onChange={(e) => setForm({ ...form, search: e.target.value })}
                            />
                            <button type="submit" className="rounded-lg bg-primary text-white text-sm font-semibold px-4 py-2">
                                Pesquisar
                            </button>
                        </form>

                        {items.length === 0 ? (
                            <div className="bg-white rounded-lg shadow-sm p-8 text-center text-neutral-700">
                                Nenhum ticket com estes filtros.
                            </div>
                        ) : (
                            <div className="bg-white rounded-lg shadow-sm overflow-x-auto">
                                <table className="min-w-full text-sm">
                                    <thead className="bg-neutral-50 text-left text-xs uppercase text-neutral-600">
                                        <tr>
                                            <th className="px-4 py-3">Ticket</th>
                                            <th className="px-4 py-3">Autor</th>
                                            <th className="px-4 py-3">Categoria</th>
                                            <th className="px-4 py-3">Atribuído</th>
                                            <th className="px-4 py-3">Atualizado</th>
                                            <th className="px-4 py-3">Estado</th>
                                            <th className="px-4 py-3">MIDA</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-neutral-50">
                                        {items.map((t) => (
                                            <tr key={t.id} className="hover:bg-neutral-50">
                                                <td className="px-4 py-3 max-w-xs">
                                                    <Link href={route("tickets.show", t.id)} className="font-semibold text-neutral-900 hover:text-accent">
                                                        <span className="block text-xs font-mono text-neutral-600">{t.reference}</span>
                                                        <span className="block truncate">{t.title}</span>
                                                    </Link>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="block">{t.author_name || "—"}</span>
                                                    <span className="block text-xs text-neutral-600">{t.author_role}</span>
                                                </td>
                                                <td className="px-4 py-3">{t.category_label}</td>
                                                <td className="px-4 py-3">{t.assignee_name || "—"}</td>
                                                <td className="px-4 py-3 whitespace-nowrap">{formatTicketDate(t.updated_at)}</td>
                                                <td className="px-4 py-3"><TicketStatusBadge status={t.status} label={t.status_label} /></td>
                                                <td className="px-4 py-3 min-w-48">
                                                    {t.mida_state === "escalated" && <span className="rounded-lg bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-800">Suporte humano necessário</span>}
                                                    {t.mida_state === "answered" && <span className="rounded-lg bg-blue-100 px-2 py-1 text-xs font-semibold text-blue-800">Resposta MIDA</span>}
                                                    {t.mida_state === "queued" && <span className="rounded-lg bg-neutral-100 px-2 py-1 text-xs font-semibold text-neutral-800">Análise MIDA pendente</span>}
                                                    {t.mida_state === "invalidated" && <span className="rounded-lg bg-neutral-100 px-2 py-1 text-xs font-semibold text-neutral-800">Análise MIDA invalidada</span>}
                                                    {t.mida_explanation && <span className="mt-1 block text-xs text-neutral-700">{t.mida_explanation}</span>}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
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
            </AuthenticatedLayout>
        </>
    );
}
