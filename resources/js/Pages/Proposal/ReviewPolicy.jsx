import React, { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router } from "@inertiajs/react";
import InputReadOnly from "@/Components/Proposals/Review/InputReadOnly";
import PolicyPriceHistory from "@/Components/PolicyPriceHistory";
import { handleToast } from "@/Components/toast";
import { Pencil, History } from "lucide-react";

const statusColors = {
    active: "bg-green-100 text-green-800",
    cancelled: "bg-red-100 text-red-800",
    suspended: "bg-yellow-100 text-yellow-800",
};

function formatDate(dateStr) {
    if (!dateStr) return "—";
    const d = new Date(dateStr);
    return d.toLocaleDateString("pt-PT");
}

function formatCurrency(value) {
    if (value === null || value === undefined) return "0,00 €";
    return Number(value).toLocaleString("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }) + " €";
}

function formatDateTime(dateStr) {
    if (!dateStr) return "—";
    const d = new Date(dateStr.replace(" ", "T"));
    if (isNaN(d.getTime())) return "—";
    return d.toLocaleString("pt-PT", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export default function ReviewPolicy({ auth, policy, userRole, numberHistory = [] }) {
    if (!policy) return null;

    // Only CEO and AdministrativeCoordinator can rename a policy. The rule is
    // enforced again server-side in PolicyController::update.
    const canEditNumber = ["CEO", "AdministrativeCoordinator"].includes(userRole);
    const [isEditOpen, setIsEditOpen] = useState(false);
    const [newNumber, setNewNumber] = useState(policy.number || "");
    const [reason, setReason] = useState("");
    const [saving, setSaving] = useState(false);
    const [editError, setEditError] = useState("");

    const submitEdit = (e) => {
        e.preventDefault();
        const trimmed = newNumber.trim();
        if (!trimmed) {
            setEditError("O número não pode estar vazio.");
            return;
        }
        if (trimmed === (policy.number || "")) {
            setIsEditOpen(false);
            return;
        }
        setSaving(true);
        setEditError("");
        router.patch(route("policy.update", policy.id), {
            number: trimmed,
            reason: reason.trim() || null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditOpen(false);
                setReason("");
                handleToast({ message: "Número da apólice atualizado.", type: "success" });
            },
            onError: (errors) => {
                setEditError(errors.number || errors.reason || "Erro ao atualizar.");
            },
            onFinish: () => setSaving(false),
        });
    };

    const status = policy.policy_status;
    const insuranceType = policy.insurance_type;
    const agent = policy.user;
    const splitting = policy.payment_splitting;
    const meta = policy.import_metadata;
    const statusKey = status?.slug || "active";
    const statusColor = statusColors[statusKey] || "bg-gray-100 text-gray-800";

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Apólice ${policy.number || policy.id}`} />

            <div className="max-w-4xl mx-auto py-8 px-4">
                {/* Header */}
                <div className="flex items-center justify-between mb-6">
                    <div className="flex items-center gap-4">
                        <button
                            onClick={() => window.history.back()}
                            className="text-accent hover:text-accent/80 text-sm font-medium"
                        >
                            &larr; Voltar
                        </button>
                        <h1 className="text-2xl font-bold text-accent">
                            Detalhes da Apólice
                        </h1>
                    </div>
                    <span className={`px-3 py-1 rounded-full text-sm font-semibold ${statusColor}`}>
                        {status?.name || "—"}
                    </span>
                </div>

                {/* Policy info */}
                <div className="bg-white rounded-xl shadow p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent mb-4">Informação da Apólice</h2>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div className="flex items-end gap-2">
                            <div className="flex-1">
                                <InputReadOnly title="Número da Apólice" value={policy.number || "—"} />
                            </div>
                            {canEditNumber && (
                                <button
                                    type="button"
                                    onClick={() => { setNewNumber(policy.number || ""); setEditError(""); setIsEditOpen(true); }}
                                    title="Editar número da apólice"
                                    className="mb-1 inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-accent border border-accent/40 bg-accent/5 rounded-md hover:bg-accent/10 hover:border-accent transition-colors"
                                >
                                    <Pencil size={14} />
                                    Editar número
                                </button>
                            )}
                        </div>
                        <InputReadOnly title="Estado" value={status?.name || "—"} />
                        <InputReadOnly title="Tipo de Seguro" value={insuranceType?.name || "—"} />
                        <InputReadOnly title="Fracionamento" value={splitting?.name || "—"} />
                        <InputReadOnly title="NIF" value={policy.nif || "—"} />
                        <InputReadOnly title="Data de Início" value={formatDate(policy.start_date)} />
                        <InputReadOnly title="Data de Cancelamento" value={formatDate(policy.cancel_date)} />
                        <InputReadOnly title="Estado de Pagamento" value={policy.current_payment_status || "—"} />
                    </div>
                </div>

                {/* API values */}
                <div className="bg-white rounded-xl shadow p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent mb-4">Valores API</h2>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <InputReadOnly title="API Base" value={formatCurrency(policy.base_api)} />
                        <InputReadOnly title="API Complementar" value={formatCurrency(policy.complementary_api)} />
                        <InputReadOnly
                            title="API Total"
                            value={formatCurrency(
                                (Number(policy.base_api) || 0) + (Number(policy.complementary_api) || 0)
                            )}
                        />
                    </div>
                </div>

                {/* Agent info */}
                {agent && (
                    <div className="bg-white rounded-xl shadow p-6 mb-6">
                        <h2 className="text-lg font-semibold text-accent mb-4">Consultor</h2>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <InputReadOnly title="Nome" value={agent.name || "—"} />
                            <InputReadOnly title="Email" value={agent.email || "—"} />
                            <InputReadOnly title="Código de Agente" value={agent.agent_code || "—"} />
                        </div>
                    </div>
                )}

                {/* Price History */}
                {policy.price_history && policy.price_history.length > 0 && (
                    <div className="bg-white rounded-xl shadow p-6 mb-6">
                        <h2 className="text-lg font-semibold text-accent mb-4">Evolução de Preço</h2>
                        <PolicyPriceHistory priceHistory={policy.price_history} />
                    </div>
                )}

                {/* Number-change history */}
                {numberHistory.length > 0 && (
                    <div className="bg-white rounded-xl shadow p-6 mb-6">
                        <h2 className="text-lg font-semibold text-accent mb-4 flex items-center gap-2">
                            <History size={18} />
                            Histórico de alterações ao número
                        </h2>
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs uppercase text-gray-500 border-b">
                                        <th className="py-2 pr-4 font-medium">Data</th>
                                        <th className="py-2 pr-4 font-medium">Número anterior</th>
                                        <th className="py-2 pr-4 font-medium">Novo número</th>
                                        <th className="py-2 pr-4 font-medium">Alterado por</th>
                                        <th className="py-2 font-medium">Motivo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {numberHistory.map((row, idx) => (
                                        <tr key={idx} className="border-b last:border-b-0">
                                            <td className="py-2 pr-4 text-gray-700 whitespace-nowrap">{formatDateTime(row.created_at)}</td>
                                            <td className="py-2 pr-4 font-mono text-gray-800">{row.old_number}</td>
                                            <td className="py-2 pr-4 font-mono text-gray-800">{row.new_number}</td>
                                            <td className="py-2 pr-4 text-gray-700">{row.changed_by || "—"}</td>
                                            <td className="py-2 text-gray-600">{row.reason || "—"}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* Import metadata */}
                {meta && (
                    <div className="bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm text-blue-800">
                        Apólice importada
                        {meta.imported_at && ` em ${formatDate(meta.imported_at)}`}
                        {meta.source_sheet && ` — Folha: ${meta.source_sheet}`}
                    </div>
                )}
            </div>

            {isEditOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4"
                    onClick={() => !saving && setIsEditOpen(false)}
                >
                    <div
                        className="w-full max-w-md bg-white rounded-2xl shadow-xl p-6"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-lg font-semibold text-accent mb-1">Editar número da apólice</h3>
                        <p className="text-xs text-gray-500 mb-4">
                            A alteração também atualiza as comissões existentes ligadas a este número e fica registada no histórico.
                        </p>
                        <form onSubmit={submitEdit} className="space-y-3">
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1">Número actual</label>
                                <div className="text-sm text-gray-800">{policy.number || "—"}</div>
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-new-number">Novo número</label>
                                <input
                                    id="policy-new-number"
                                    type="text"
                                    value={newNumber}
                                    onChange={(e) => setNewNumber(e.target.value)}
                                    autoFocus
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-edit-reason">Motivo (opcional)</label>
                                <input
                                    id="policy-edit-reason"
                                    type="text"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    placeholder="Ex.: typo na importação, renumeração da seguradora"
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            {editError && (
                                <div className="text-sm text-red-600">{editError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setIsEditOpen(false)}
                                    disabled={saving}
                                    className="px-4 py-2 text-sm border border-gray-300 rounded-lg hover:bg-gray-50"
                                >
                                    Cancelar
                                </button>
                                <button
                                    type="submit"
                                    disabled={saving}
                                    className="px-4 py-2 text-sm bg-accent text-white rounded-lg hover:bg-accent/90 disabled:opacity-60"
                                >
                                    {saving ? "A guardar..." : "Guardar"}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
