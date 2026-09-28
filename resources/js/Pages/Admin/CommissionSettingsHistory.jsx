import { Head, Link, router } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { useEffect, useRef, useState } from "react";
import { ROLE_LABELS } from "@/Utils/roleLabels";

// -------------------------------------------------------
// Label maps
// -------------------------------------------------------
const CATEGORY_LABELS = {
    first_year: "1º Ano",
    wallet: "Carteira",
    wallet_extra: "Carteira Extra",
    global: "Global",
    rappel: "Rappel",
    royal: "Royal",
    retention: "Retenção",
    wallet_unlock: "Desbloqueio Carteira",
    funding_global: "Financiamento Global",
    credit_gc_process_fee: "Comissão GC por Processo",
    credit_team_override: "Override Gestor(a) de Crédito",
};

const KEY_LABELS = {
    base_commission: "Comissão Base",
    complementary_commission: "Comissão Complementar",
    extra_base_commission: "Extra Base",
    extra_complementary_commission: "Extra Complementar",
    tiers: "Patamares",
    insurance_types_slugs: "Tipos de Seguro",
    threshold: "Limite",
    percentage_below: "% Abaixo do Limite",
    percentage_qualified: "% Qualificado",
    values: "Valores",
    api_threshold: "Limite API",
    percentage: "Percentagem",
    commission_rate: "Taxa de Comissão",
};


const SLUG_LABELS = {
    "home-life": "Vida Habitação",
    "full-life": "Vida Pleno",
    "health-hospitalization": "Saúde / Hospitalização",
    "personal-accidents": "Acidentes Pessoais",
};

// -------------------------------------------------------
// Helpers
// -------------------------------------------------------
function formatDate(dateStr) {
    if (!dateStr) return "—";
    const d = new Date(dateStr);
    if (isNaN(d.getTime())) return dateStr;
    return d.toLocaleString("pt-PT", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

function formatValue(key, value) {
    if (value === null || value === undefined) return "—";
    // Per-user exception rows are emptied rather than deleted, to keep the audit trail.
    if (typeof value === "string" && value.trim() === "") return "Sem exceção";

    // Try to parse JSON (tiers, slugs, etc.)
    try {
        const parsed = JSON.parse(value);
        if (parsed !== null && typeof parsed === "object") {
            return (
                <span className="font-mono text-xs break-all">
                    {JSON.stringify(parsed, null, 2)}
                </span>
            );
        }
    } catch {
        // not JSON
    }

    // Percentage keys — stored as decimal (e.g. 0.12 = 12%)
    const pctKeys = [
        "base_commission", "complementary_commission",
        "extra_base_commission", "extra_complementary_commission",
        "percentage", "commission_rate",
        "percentage_below", "percentage_qualified",
    ];
    if (pctKeys.includes(key)) {
        const num = parseFloat(value);
        // Up to 3 decimals, trailing zeros trimmed — rates like 0,225% would
        // otherwise round away to 0,23%.
        if (!isNaN(num)) return `${parseFloat((num * 100).toFixed(3))}%`;
    }

    return value;
}

function settingLabel(audit) {
    const parts = [];
    if (audit.category) parts.push(CATEGORY_LABELS[audit.category] || audit.category);
    if (audit.role) parts.push(ROLE_LABELS[audit.role] || audit.role);
    // Only present on per-user exception rows.
    if (audit.target_user_name) parts.push(audit.target_user_name);
    if (audit.insurance_type_slug) parts.push(SLUG_LABELS[audit.insurance_type_slug] || audit.insurance_type_slug);
    if (audit.setting_key) parts.push(KEY_LABELS[audit.setting_key] || audit.setting_key);
    return parts.join(" › ");
}

// -------------------------------------------------------
// Main component
// -------------------------------------------------------
export default function CommissionSettingsHistory({ auth, audits, filters }) {
    const [category, setCategory] = useState(filters?.category || "");
    const [role, setRole] = useState(filters?.role || "");
    const isFirstRender = useRef(true);

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        router.get(
            route("admin.commission-settings.history"),
            { category: category || undefined, role: role || undefined },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    }, [category, role]);

    const clearFilters = () => {
        setCategory("");
        setRole("");
    };

    return (
        <>
            <Head title="Histórico de Configurações de Comissões" />
            <AuthenticatedLayout user={auth.user} news={true}>
                <div className="py-8">
                    <div className="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">

                        {/* Header */}
                        <div className="bg-white rounded-2xl p-6 flex items-start justify-between gap-4">
                            <div>
                                <h2 className="text-2xl font-black text-primary">
                                    Histórico de Configurações
                                </h2>
                                <p className="text-sm text-neutral-600 mt-1">
                                    Registo de todas as alterações às configurações de comissões.
                                </p>
                            </div>
                            <Link
                                href={route("admin.commission-settings.index")}
                                className="shrink-0 text-sm text-primary font-semibold underline underline-offset-2 hover:opacity-70"
                            >
                                ← Voltar
                            </Link>
                        </div>

                        {/* Filters */}
                        <div className="bg-white rounded-2xl p-4 flex flex-wrap items-end gap-3">
                            <div className="flex flex-col gap-1">
                                <label className="text-xs text-neutral-600 font-medium">Categoria</label>
                                <select
                                    value={category}
                                    onChange={(e) => setCategory(e.target.value)}
                                    className="border border-neutral-200 rounded-lg px-3 py-1.5 text-sm focus:ring-primary focus:border-primary"
                                >
                                    <option value="">Todas</option>
                                    {Object.entries(CATEGORY_LABELS).map(([k, v]) => (
                                        <option key={k} value={k}>{v}</option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex flex-col gap-1">
                                <label className="text-xs text-neutral-600 font-medium">Cargo</label>
                                <select
                                    value={role}
                                    onChange={(e) => setRole(e.target.value)}
                                    className="border border-neutral-200 rounded-lg px-3 py-1.5 text-sm focus:ring-primary focus:border-primary"
                                >
                                    <option value="">Todos</option>
                                    {Object.entries(ROLE_LABELS).map(([k, v]) => (
                                        <option key={k} value={k}>{v}</option>
                                    ))}
                                </select>
                            </div>
                            {(category || role) && (
                                <button
                                    onClick={clearFilters}
                                    className="text-sm text-neutral-600 underline hover:text-neutral-800"
                                >
                                    Limpar
                                </button>
                            )}
                        </div>

                        {/* Table */}
                        <div className="bg-white rounded-2xl overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="text-xs text-neutral-600 uppercase bg-neutral-50 border-b border-neutral-100">
                                        <tr>
                                            <th className="px-4 py-3 text-left">Data</th>
                                            <th className="px-4 py-3 text-left">Utilizador</th>
                                            <th className="px-4 py-3 text-left">Configuração</th>
                                            <th className="px-4 py-3 text-left">Valor Anterior</th>
                                            <th className="px-4 py-3 text-left">Novo Valor</th>
                                            <th className="px-4 py-3 text-left">Razão</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-neutral-50">
                                        {audits.data.length === 0 ? (
                                            <tr>
                                                <td colSpan={6} className="px-4 py-8 text-center text-neutral-600">
                                                    Nenhuma alteração registada.
                                                </td>
                                            </tr>
                                        ) : (
                                            audits.data.map((audit) => (
                                                <tr key={audit.id} className="hover:bg-neutral-50">
                                                    <td className="px-4 py-3 whitespace-nowrap text-neutral-700">
                                                        {formatDate(audit.created_at)}
                                                    </td>
                                                    <td className="px-4 py-3 font-medium text-neutral-900">
                                                        {audit.user_name}
                                                    </td>
                                                    <td className="px-4 py-3 text-neutral-800">
                                                        {settingLabel(audit)}
                                                    </td>
                                                    <td className="px-4 py-3 text-red-600 font-mono text-xs">
                                                        {formatValue(audit.setting_key, audit.old_value)}
                                                    </td>
                                                    <td className="px-4 py-3 text-green-700 font-mono text-xs">
                                                        {formatValue(audit.setting_key, audit.new_value)}
                                                    </td>
                                                    <td className="px-4 py-3 text-neutral-600 italic">
                                                        {audit.change_reason || "—"}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            {/* Pagination */}
                            {audits.links && audits.links.length > 3 && (
                                <div className="px-4 py-3 border-t border-neutral-50 flex justify-center flex-wrap gap-1">
                                    {audits.links.map((link, index) => (
                                        <Link
                                            key={index}
                                            href={link.url || "#"}
                                            className={`px-3 py-1.5 rounded-full text-sm ${
                                                link.active
                                                    ? "bg-primary text-white"
                                                    : "bg-neutral-50 text-neutral-800 hover:bg-neutral-100"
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
        </>
    );
}
