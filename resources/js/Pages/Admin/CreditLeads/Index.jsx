import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import { Users, Search, Download, Eye, Trash2, UserPlus } from "lucide-react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import TextInput from "@/Components/TextInput";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import AssignLeadDialog from "./AssignLeadDialog";

// LF-1131 — listagem das leads do simulador de crédito público. Antes disto a
// tabela era write-only: nada lia, exportava ou apagava os dados recolhidos no
// formulário público, e por isso um pedido de acesso/apagamento (RGPD) não era
// servível.

const formatDate = (value) => {
    if (!value) return "—";
    try {
        return new Date(value.replace(" ", "T")).toLocaleString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
        });
    } catch {
        return value;
    }
};

const formatMoney = (value) => {
    if (value === null || value === undefined) return "—";
    return `${Number(value).toLocaleString("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })} €`;
};

// `canManage` vem do servidor (acesso total: CEO / SuperAdmin / Super Gestor(a)
// de Crédito). Quem chega aqui pelo caminho restrito — porque tem leads
// atribuídas — vê só as suas e não exporta, não apaga e não atribui.
export default function CreditLeadsIndex({
    auth,
    leads,
    filters = {},
    canManage = false,
    assignableUsers = [],
}) {
    const [search, setSearch] = useState(filters.search || "");
    const [leadToDelete, setLeadToDelete] = useState(null);
    const [leadToAssign, setLeadToAssign] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const submitSearch = (event) => {
        event.preventDefault();
        router.get(
            route("admin.credit-leads.index"),
            search ? { search } : {},
            { preserveState: true, replace: true },
        );
    };

    const clearSearch = () => {
        setSearch("");
        router.get(route("admin.credit-leads.index"), {}, { preserveState: true, replace: true });
    };

    const confirmDelete = () => {
        if (!leadToDelete) return;
        setDeleting(true);
        router.delete(route("admin.credit-leads.destroy", leadToDelete.id), {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setLeadToDelete(null);
            },
        });
    };

    const rows = leads?.data || [];

    return (
        <>
            <Head title="Leads do Simulador" />
            <AuthenticatedLayout
                user={auth.user}
                news={false}
                header={
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Leads do Simulador de Crédito
                    </h2>
                }
            >
                <div className="py-12">
                    <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                        <div className="mb-6 flex flex-wrap justify-between items-center gap-4">
                            <h1 className="text-3xl font-bold text-primary flex items-center gap-2">
                                <Users className="w-7 h-7" />
                                Leads do Simulador
                            </h1>
                            {canManage && (
                                <a
                                    href={route("admin.credit-leads.export", search ? { search } : {})}
                                    className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-primary text-white font-semibold hover:opacity-90"
                                >
                                    <Download className="w-4 h-4" />
                                    Exportar CSV
                                </a>
                            )}
                        </div>

                        <p className="mb-6 text-sm text-gray-600">
                            {canManage ? (
                                <>
                                    Contactos deixados no simulador público. Apagar uma lead serve o
                                    direito ao esquecimento (RGPD) e fica registado, tal como cada
                                    atribuição.
                                </>
                            ) : (
                                <>
                                    As leads do simulador que lhe foram atribuídas. Só vê estas — a
                                    listagem completa é da Super Gestora de Crédito.
                                </>
                            )}
                        </p>

                        <form onSubmit={submitSearch} className="mb-6 flex flex-wrap gap-2 items-center">
                            <div className="relative flex-1 min-w-[240px]">
                                <Search className="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <TextInput
                                    type="text"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Pesquisar por nome, email ou telefone"
                                    className="w-full pl-9"
                                />
                            </div>
                            <button
                                type="submit"
                                className="px-4 py-2 rounded-lg bg-primary text-white font-semibold hover:opacity-90"
                            >
                                Pesquisar
                            </button>
                            {filters.search ? (
                                <button
                                    type="button"
                                    onClick={clearSearch}
                                    className="px-4 py-2 rounded-lg bg-gray-100 text-gray-700 font-semibold hover:bg-gray-200"
                                >
                                    Limpar
                                </button>
                            ) : null}
                        </form>

                        <div className="bg-white rounded-xl shadow overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="min-w-full divide-y divide-gray-200">
                                    <thead className="bg-gray-50">
                                        <tr>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Data</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Nome</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Email</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Telefone</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Montante</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Prazo</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Marketing</th>
                                            <th className="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Responsável</th>
                                            <th className="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">Ações</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {rows.length === 0 ? (
                                            <tr>
                                                <td colSpan={9} className="px-4 py-10 text-center text-gray-500">
                                                    {filters.search
                                                        ? "Nenhuma lead corresponde à pesquisa."
                                                        : "Ainda não entrou nenhuma lead pelo simulador."}
                                                </td>
                                            </tr>
                                        ) : (
                                            rows.map((lead) => (
                                                <tr key={lead.id} className="hover:bg-gray-50">
                                                    <td className="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{formatDate(lead.created_at)}</td>
                                                    <td className="px-4 py-3 text-sm font-medium text-gray-900">{lead.name}</td>
                                                    <td className="px-4 py-3 text-sm text-gray-600">{lead.email}</td>
                                                    <td className="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{lead.phone}</td>
                                                    <td className="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{formatMoney(lead.loan_amount)}</td>
                                                    <td className="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{lead.term_years} anos</td>
                                                    <td className="px-4 py-3 text-sm">
                                                        <span
                                                            className={`px-2 py-1 rounded-full text-xs font-semibold ${
                                                                lead.marketing_consent
                                                                    ? "bg-green-100 text-green-800"
                                                                    : "bg-gray-100 text-gray-600"
                                                            }`}
                                                        >
                                                            {lead.marketing_consent ? "Sim" : "Não"}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 text-sm whitespace-nowrap">
                                                        {lead.assigned_user_name ? (
                                                            <span className="font-medium text-gray-900">{lead.assigned_user_name}</span>
                                                        ) : (
                                                            <span className="text-gray-400">Por atribuir</span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                        <Link
                                                            href={route("admin.credit-leads.show", lead.id)}
                                                            className="inline-flex items-center gap-1 px-2 py-1 text-sm text-primary hover:underline"
                                                            title="Ver detalhe"
                                                        >
                                                            <Eye className="w-4 h-4" />
                                                            Ver
                                                        </Link>
                                                        {canManage && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setLeadToAssign(lead)}
                                                                    className="inline-flex items-center gap-1 px-2 py-1 text-sm text-primary hover:underline"
                                                                    title="Atribuir lead"
                                                                >
                                                                    <UserPlus className="w-4 h-4" />
                                                                    Atribuir
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setLeadToDelete(lead)}
                                                                    className="inline-flex items-center gap-1 px-2 py-1 text-sm text-red-600 hover:underline"
                                                                    title="Apagar lead"
                                                                >
                                                                    <Trash2 className="w-4 h-4" />
                                                                    Apagar
                                                                </button>
                                                            </>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            {leads?.links && leads.links.length > 3 && (
                                <div className="px-4 py-3 border-t border-gray-100 flex justify-center flex-wrap gap-1">
                                    {leads.links.map((link, index) => (
                                        <Link
                                            key={index}
                                            href={link.url || "#"}
                                            className={`px-3 py-1.5 rounded text-sm ${
                                                link.active
                                                    ? "bg-primary text-white"
                                                    : "bg-gray-100 text-gray-700 hover:bg-gray-200"
                                            } ${!link.url && "opacity-50 cursor-not-allowed pointer-events-none"}`}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </AuthenticatedLayout>

            <AssignLeadDialog
                lead={leadToAssign}
                users={assignableUsers}
                isOpen={!!leadToAssign}
                onClose={() => setLeadToAssign(null)}
            />

            <DeleteConfirmationDialog
                isOpen={!!leadToDelete}
                onClose={() => setLeadToDelete(null)}
                onConfirm={confirmDelete}
                loading={deleting}
                title="Apagar lead"
                itemName={leadToDelete?.name}
                itemType="lead"
                confirmText="Apagar Definitivamente"
                description={
                    leadToDelete
                        ? `Vai apagar definitivamente a lead de "${leadToDelete.name}" (${leadToDelete.email}), incluindo os dados da simulação. Fica registado quem apagou e quando, sem guardar os dados pessoais. Esta ação não pode ser desfeita.`
                        : undefined
                }
            />
        </>
    );
}
