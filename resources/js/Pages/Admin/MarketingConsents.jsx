import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

const STATUS_META = {
    active: { label: "Ativo", className: "bg-green-100 text-green-800" },
    pending: { label: "Por confirmar", className: "bg-yellow-100 text-yellow-800" },
    declined: { label: "Recusado", className: "bg-neutral-50 text-neutral-800" },
    withdrawn: { label: "Retirado", className: "bg-red-100 text-red-800" },
};

const SOURCE_LABELS = {
    contact_form: "Contacto",
    recruitment: "Recrutamento",
    financing: "Financiamento",
    simulator: "Simulador",
    // LF-225: the optional box on the credit process's RGPD signing page. Kept
    // in this list so these consents read as a named origin and not as a raw
    // slug — they are the ones a gestor is most likely to be asked about.
    credit_process: "Processo de crédito",
};

// Os filtros aplicados que a exportação leva (sem chaves vazias no URL).
export function exportParams(filters) {
    const params = {};
    if (filters?.search) params.search = filters.search;
    if (filters?.status) params.status = filters.status;
    return params;
}

function StatusBadge({ status }) {
    const meta = STATUS_META[status] || {
        label: status,
        className: "bg-neutral-50 text-neutral-800",
    };
    return (
        <span
            className={`inline-flex px-2 py-1 text-xs font-semibold rounded-full ${meta.className}`}
        >
            {meta.label}
        </span>
    );
}

export default function MarketingConsents({ auth, consents, filters, stats, confirmationEmailEnabled = true, can = {} }) {
    const items = consents.data ?? [];
    const [search, setSearch] = useState(filters?.search ?? "");
    const [status, setStatus] = useState(filters?.status ?? "");

    const applyFilters = (e) => {
        if (e) e.preventDefault();
        router.get(
            route("admin.marketing-consents.index"),
            { search, status },
            { preserveState: true, replace: true }
        );
    };

    const handleWithdraw = (id, email) => {
        if (
            !window.confirm(
                `Retirar o consentimento de marketing de ${email}? Deixará de receber comunicações.`
            )
        ) {
            return;
        }
        router.post(route("admin.marketing-consents.withdraw", id), {}, {
            preserveScroll: true,
        });
    };

    return (
        <>
            <Head title="Consentimentos de Marketing" />
            <AuthenticatedLayout
                user={auth.user}
                header={
                    <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                        Consentimentos de Marketing
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-6xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6">
                            <h1 className="text-3xl font-bold text-primary mb-1">
                                Consentimentos de Marketing
                            </h1>
                            <p className="text-neutral-600 text-sm">
                                Estado de cada consentimento de marketing. Os recolhidos nos formulários públicos só contam como ativos depois de confirmados (double opt-in); os recolhidos na assinatura do RGPD de um processo de crédito ficam ativos de imediato, porque aí a caixa de correio já foi provada pela ligação que levou o titular à página. Em qualquer dos casos, deixam de contar quando forem retirados.
                            </p>
                        </div>

                        {!confirmationEmailEnabled && (
                            <div className="mb-6 p-4 rounded-lg bg-yellow-50 border border-yellow-300 text-yellow-800 text-sm">
                                <strong>Aviso:</strong> o email de confirmação de subscrição (double opt-in) está desativado ou em falta nas Definições de Email. Enquanto assim estiver, as novas subscrições <strong>vindas dos formulários públicos</strong> não recebem confirmação e ficam permanentemente em &quot;Por confirmar&quot;. As da assinatura do RGPD não dependem deste email.
                            </div>
                        )}

                        <div className="grid grid-cols-2 md:grid-cols-5 gap-4 mb-6">
                            <div className="bg-white rounded-lg shadow-sm p-4">
                                <div className="text-2xl font-bold text-green-700">{stats?.active ?? 0}</div>
                                <div className="text-xs text-neutral-600 uppercase">Ativos</div>
                            </div>
                            <div className="bg-white rounded-lg shadow-sm p-4">
                                <div className="text-2xl font-bold text-yellow-600">{stats?.pending ?? 0}</div>
                                <div className="text-xs text-neutral-600 uppercase">Por confirmar</div>
                            </div>
                            <div className="bg-white rounded-lg shadow-sm p-4">
                                <div className="text-2xl font-bold text-red-700">{stats?.withdrawn ?? 0}</div>
                                <div className="text-xs text-neutral-600 uppercase">Retirados</div>
                            </div>
                            <div className="bg-white rounded-lg shadow-sm p-4">
                                <div className="text-2xl font-bold text-neutral-700">{stats?.declined ?? 0}</div>
                                <div className="text-xs text-neutral-600 uppercase">Recusados</div>
                            </div>
                            <div className="bg-white rounded-lg shadow-sm p-4">
                                <div className="text-2xl font-bold text-neutral-900">{stats?.total ?? 0}</div>
                                <div className="text-xs text-neutral-600 uppercase">Total</div>
                            </div>
                        </div>

                        <form onSubmit={applyFilters} className="flex flex-col sm:flex-row gap-3 mb-4">
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Pesquisar por email ou nome"
                                className={cn(fieldClass(), "flex-1")}
                            />
                            <select
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className={cn(fieldClass(), "pr-10")}
                            >
                                <option value="">Todos os estados</option>
                                <option value="active">Ativos</option>
                                <option value="pending">Por confirmar</option>
                                <option value="withdrawn">Retirados</option>
                                <option value="declined">Recusados</option>
                            </select>
                            <Button variant="dark"
                                type="submit"
                            >
                                Filtrar
                            </Button>
                            {/* LF-1141: leva os filtros APLICADOS (os do URL), não o que está escrito e ainda não foi filtrado. */}
                            {can.export && (
                                <Button variant="secondary" asChild>
                                    <a href={route("admin.marketing-consents.export", exportParams(filters))}>Exportar CSV</a>
                                </Button>
                            )}
                        </form>

                        <div className="bg-white rounded-lg shadow-sm overflow-hidden">
                            {items.length > 0 ? (
                                <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead className="bg-neutral-50">
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Email</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Nome</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Origem</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Estado</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Confirmado</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Recolhido</th>
                                                <th className="px-4 py-3 text-right text-xs font-medium text-neutral-600 uppercase tracking-wider">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {items.map((c) => (
                                                <tr key={c.id} className="hover:bg-neutral-50">
                                                    <td className="px-4 py-4 whitespace-nowrap text-sm font-medium text-neutral-900">{c.email}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap text-sm text-neutral-600">{c.name || "—"}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap text-sm text-neutral-600">{SOURCE_LABELS[c.source] || c.source}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        <StatusBadge status={c.status} />
                                                        {/* LF-1819 — validação de 13/11: o servidor já mandava confirmed_earlier
                                                            (LF-1648), mas o ecrã não o mostrava. */}
                                                        {c.confirmed_earlier && (
                                                            <div className="text-xs text-neutral-600 mt-1">Confirmado anteriormente</div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-4 whitespace-nowrap text-sm text-neutral-600">{c.confirmed_at || "—"}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap text-sm text-neutral-600">{c.created_at || "—"}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap text-right text-sm">
                                                        {c.can_withdraw ? (
                                                            <button
                                                                onClick={() => handleWithdraw(c.id, c.email)}
                                                                className="text-red-600 hover:text-red-800 font-medium"
                                                            >
                                                                Retirar
                                                            </button>
                                                        ) : (
                                                            <span className="text-neutral-600">—</span>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : (
                                <div className="p-8 text-center text-neutral-600">
                                    Nenhum consentimento encontrado.
                                </div>
                            )}
                        </div>

                        {consents.links && consents.links.length > 3 && (
                            <div className="flex flex-wrap gap-1 justify-center mt-6">
                                {consents.links.map((link, i) => (
                                    <Link
                                        key={i}
                                        href={link.url || "#"}
                                        preserveState
                                        className={`px-3 py-1 rounded-full text-sm ${
                                            link.active
                                                ? "bg-primary text-white"
                                                : link.url
                                                ? "bg-white text-neutral-800 hover:bg-neutral-50"
                                                : "bg-white text-neutral-600 cursor-not-allowed"
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
