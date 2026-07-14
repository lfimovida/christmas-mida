import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useMemo, useState } from "react";
import { Link } from "@inertiajs/react";
import { FaExclamationTriangle } from "react-icons/fa";
import SearchableUserSelect from "@/Components/SearchableUserSelect";

const STATUS_LABELS = {
    some_overdue: "Em atraso",
    in_collection: "Em cobrança",
    cancelled: "Cancelada",
};

const STATUS_STYLES = {
    some_overdue: "bg-yellow-100 text-yellow-800",
    in_collection: "bg-orange-100 text-orange-800",
    cancelled: "bg-red-100 text-red-800",
};

const fmtDate = (d) => {
    if (!d) return "—";
    try {
        return new Date(d).toLocaleDateString("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" });
    } catch {
        return d;
    }
};

export default function AtRisk({ auth, policies = [], counts = {}, canSeeAll = false, showOwner = false }) {
    const [query, setQuery] = useState("");
    const [statusFilter, setStatusFilter] = useState("");
    const [consultorFilter, setConsultorFilter] = useState("");

    // Distinct consultants (owners) present in the list, for the quick filter.
    // Only relevant when the user sees more than one owner's book (showOwner).
    const consultores = useMemo(() => {
        const byId = new Map();
        policies.forEach((p) => {
            if (p.owner_user_id && !byId.has(p.owner_user_id)) {
                byId.set(p.owner_user_id, p.owner_name || `#${p.owner_user_id}`);
            }
        });
        return [...byId.entries()]
            .map(([id, name]) => ({ id: String(id), name }))
            .sort((a, b) => a.name.localeCompare(b.name, "pt"));
    }, [policies]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return policies.filter((p) => {
            if (statusFilter && p.status !== statusFilter) return false;
            if (consultorFilter && String(p.owner_user_id) !== consultorFilter) return false;
            if (!q) return true;
            return (
                (p.policy_number || "").toLowerCase().includes(q) ||
                (p.holder_name || "").toLowerCase().includes(q) ||
                (p.nif || "").includes(q) ||
                (p.owner_name || "").toLowerCase().includes(q)
            );
        });
    }, [policies, query, statusFilter, consultorFilter]);

    // The list only carries at-risk policies (some_overdue / in_collection), so
    // only those cards filter the table. "Canceladas" is shown as context
    // (already-cancelled policies are past risk and not in this list), so it is
    // informational rather than a filter that would yield an empty table.
    const cards = [
        { key: "some_overdue", label: "Em atraso", value: counts.some_overdue ?? 0, bg: "bg-yellow-50", interactive: true },
        { key: "in_collection", label: "Em cobrança", value: counts.in_collection ?? 0, bg: "bg-orange-50", interactive: true },
        { key: "cancelled", label: "Canceladas", value: counts.cancelled ?? 0, bg: "bg-red-50", interactive: false },
    ];

    return (
        <GenericResponsibilityLayout auth={auth} headerTitle="Apólices em Risco" title="Apólices em Risco de Cancelamento">
            <div className="mt-10 bg-white rounded-3xl rounded-tr-none p-8">
                <div className="flex items-center gap-3 mb-6">
                    <FaExclamationTriangle className="text-amber-500" size={26} />
                    <p className="text-xs text-gray-500">
                        Apólices com pagamentos pendentes/em cobrança, atualizadas via Sincronização RVS.
                        {canSeeAll ? " A ver toda a empresa." : showOwner ? " A ver a sua equipa." : " A ver a sua carteira."}
                    </p>
                </div>

                <div className="grid grid-cols-3 gap-4 mb-6">
                    {cards.map((c) =>
                        c.interactive ? (
                            <button
                                key={c.key}
                                type="button"
                                onClick={() => setStatusFilter(statusFilter === c.key ? "" : c.key)}
                                className={`text-left p-4 rounded-xl border transition ${
                                    statusFilter === c.key ? "border-primary ring-2 ring-primary/30" : "border-gray-200"
                                } ${c.bg}`}
                            >
                                <p className="text-3xl font-bold text-gray-800">{c.value}</p>
                                <p className="text-sm text-gray-600">{c.label}</p>
                            </button>
                        ) : (
                            <div
                                key={c.key}
                                className="text-left p-4 rounded-xl border border-dashed border-gray-300 bg-gray-50 cursor-default"
                                title="Apólices já canceladas (fora da lista de risco) — apenas informativo"
                            >
                                <p className="text-3xl font-bold text-gray-500">{c.value}</p>
                                <p className="text-sm text-gray-500">
                                    {c.label}
                                    <span className="ml-1 text-[10px] uppercase tracking-wide text-gray-400">(informativo)</span>
                                </p>
                            </div>
                        )
                    )}
                </div>

                <div className="flex flex-wrap justify-end items-end gap-3 mb-4">
                    {showOwner && (
                        <div className="w-64">
                            <SearchableUserSelect
                                title="Consultor"
                                optional
                                placeholder="Todos os consultores"
                                options={[{ id: "", name: "Todos os consultores" }, ...consultores]}
                                value={consultorFilter}
                                onChange={(id) => setConsultorFilter(id)}
                            />
                        </div>
                    )}
                    <div className="flex flex-col w-80">
                        <div className="inline-flex">
                            <span className="text-primary uppercase font-bold">Pesquisar</span>
                        </div>
                        <div className="relative mt-2">
                            <input
                                type="text"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Apólice, cliente, NIF ou consultor..."
                                className="w-full rounded-3xl bg-primary-light text-black border-none focus:border-none focus:ring-0 px-4 py-2"
                            />
                        </div>
                    </div>
                </div>

                {filtered.length === 0 ? (
                    <p className="text-gray-500 text-sm py-8 text-center">Sem apólices em risco.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <thead>
                                <tr className="bg-gray-100 text-gray-700 text-left">
                                    <th className="p-2 border">Apólice</th>
                                    <th className="p-2 border">Cliente</th>
                                    <th className="p-2 border">NIF</th>
                                    <th className="p-2 border">Tipo</th>
                                    <th className="p-2 border">Estado</th>
                                    <th className="p-2 border text-right">Dias em atraso</th>
                                    <th className="p-2 border">Vencimento</th>
                                    <th className="p-2 border">Posição SDD</th>
                                    {showOwner && <th className="p-2 border">Consultor</th>}
                                    {showOwner && <th className="p-2 border">Contacto</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {filtered.map((p) => (
                                    <tr key={p.policy_id} className="odd:bg-white even:bg-gray-50">
                                        <td className="p-2 border font-mono font-semibold">
                                            <Link
                                                href={route("proposal.review-policy", { id: p.policy_id })}
                                                className="text-primary hover:underline"
                                                title="Abrir apólice"
                                            >
                                                {p.policy_number}
                                            </Link>
                                        </td>
                                        <td className="p-2 border">
                                            {p.holder_name
                                                ? p.holder_name
                                                : p.nif
                                                    ? <span className="text-gray-400 italic">Cliente (NIF {p.nif})</span>
                                                    : "—"}
                                        </td>
                                        <td className="p-2 border font-mono">{p.nif || "—"}</td>
                                        <td className="p-2 border">{p.insurance_type || "—"}</td>
                                        <td className="p-2 border">
                                            <span className={`text-xs px-2 py-0.5 rounded-full font-medium ${STATUS_STYLES[p.status] || "bg-gray-100 text-gray-700"}`}>
                                                {STATUS_LABELS[p.status] || p.status}
                                            </span>
                                        </td>
                                        <td className="p-2 border text-right">{p.days_overdue > 0 ? p.days_overdue : "—"}</td>
                                        <td className="p-2 border">{fmtDate(p.due_date)}</td>
                                        <td className="p-2 border">{p.posicao_sdd || "—"}</td>
                                        {showOwner && <td className="p-2 border">{p.owner_name || "—"}</td>}
                                        {showOwner && <td className="p-2 border font-mono">{p.owner_phone || "—"}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </GenericResponsibilityLayout>
    );
}
