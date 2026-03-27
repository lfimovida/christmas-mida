import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link } from "@inertiajs/react";
import InputReadOnly from "@/Components/Proposals/Review/InputReadOnly";
import PolicyPriceHistory from "@/Components/PolicyPriceHistory";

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

export default function ReviewPolicy({ auth, policy, userRole }) {
    if (!policy) return null;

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
                        <InputReadOnly title="Número da Apólice" value={policy.number || "—"} />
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

                {/* Import metadata */}
                {meta && (
                    <div className="bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm text-blue-800">
                        Apólice importada
                        {meta.imported_at && ` em ${formatDate(meta.imported_at)}`}
                        {meta.source_sheet && ` — Folha: ${meta.source_sheet}`}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
