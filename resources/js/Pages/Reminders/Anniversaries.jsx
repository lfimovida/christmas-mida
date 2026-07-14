import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useMemo, useState } from "react";
import { Link } from "@inertiajs/react";
import { FaBirthdayCake } from "react-icons/fa";

const fmtDate = (d) => {
    if (!d) return "—";
    try {
        return new Date(d).toLocaleDateString("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" });
    } catch {
        return d;
    }
};

export default function Anniversaries({ auth, clients = [], leadDays = 7, windowDays = 60, canSeeAll = false, showOwner = false, initialSearch = "" }) {
    const [query, setQuery] = useState(initialSearch);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) return clients;
        return clients.filter(
            (c) =>
                (c.name || "").toLowerCase().includes(q) ||
                (c.nif || "").includes(q) ||
                (c.owner_name || "").toLowerCase().includes(q)
        );
    }, [clients, query]);

    return (
        <GenericResponsibilityLayout auth={auth} headerTitle="Aniversários" title="Aniversários de Clientes">
            <div className="mt-10 bg-white rounded-3xl rounded-tr-none p-8">
                <div className="flex flex-wrap items-center justify-between gap-4 mb-6">
                    <div className="flex items-center gap-3">
                        <FaBirthdayCake className="text-primary" size={28} />
                        <div>
                            <p className="text-gray-700 font-medium">
                                {filtered.length} aniversário(s) nos próximos {windowDays} dias
                            </p>
                            <p className="text-xs text-gray-500">
                                Lembretes automáticos {leadDays} dia(s) antes e no próprio dia; fins de semana e feriados
                                são antecipados para o dia útil anterior. Só aparecem clientes com apólice ativa
                                (proposta aprovada ou já na carteira) e data de nascimento registada.
                                {canSeeAll ? " (a ver toda a empresa)" : showOwner ? " (a ver a sua equipa)" : " (a ver a sua carteira)"}
                            </p>
                        </div>
                    </div>
                    <input
                        type="text"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Pesquisar cliente, NIF ou consultor..."
                        className="border p-2 rounded-md text-sm w-72 focus:border-primary"
                    />
                </div>

                {filtered.length === 0 ? (
                    <p className="text-gray-500 text-sm py-8 text-center">Sem aniversários no período.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <thead>
                                <tr className="bg-gray-100 text-gray-700 text-left">
                                    <th className="p-2 border">Cliente</th>
                                    <th className="p-2 border">NIF</th>
                                    <th className="p-2 border">Contacto</th>
                                    <th className="p-2 border">Aniversário</th>
                                    <th className="p-2 border">Lembrete (dia útil)</th>
                                    <th className="p-2 border text-center">Faz</th>
                                    <th className="p-2 border text-center">Faltam</th>
                                    {showOwner && <th className="p-2 border">Consultor</th>}
                                    {showOwner && <th className="p-2 border">Contacto Consultor</th>}
                                    <th className="p-2 border text-center">Apólices</th>
                                </tr>
                            </thead>
                            <tbody>
                                {filtered.map((c, idx) => (
                                    <tr key={`${c.owner_user_id}-${c.nif}-${idx}`} className="odd:bg-white even:bg-gray-50">
                                        <td className="p-2 border font-medium">{c.name || "—"}</td>
                                        <td className="p-2 border font-mono">{c.nif || "—"}</td>
                                        <td className="p-2 border font-mono">{c.client_phone || "—"}</td>
                                        <td className="p-2 border">{fmtDate(c.next_birthday)}</td>
                                        <td className="p-2 border">
                                            {fmtDate(c.observed_date)}
                                            {c.is_weekend_or_holiday && (
                                                <span className="ml-2 text-xs bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded">
                                                    antecipado
                                                </span>
                                            )}
                                        </td>
                                        <td className="p-2 border text-center">{c.turning_age} anos</td>
                                        <td className="p-2 border text-center">
                                            {c.days_until === 0 ? (
                                                <span className="text-xs bg-primary/10 text-primary px-2 py-0.5 rounded-full font-medium">Hoje</span>
                                            ) : (
                                                `${c.days_until} dia(s)`
                                            )}
                                        </td>
                                        {showOwner && <td className="p-2 border">{c.owner_name || "—"}</td>}
                                        {showOwner && <td className="p-2 border font-mono">{c.owner_phone || "—"}</td>}
                                        <td className="p-2 border">
                                            {c.policies?.length ? (
                                                <div className="flex flex-col gap-1">
                                                    {c.policies.map((pol, i) => (
                                                        <Link
                                                            key={pol.id ?? i}
                                                            href={route("proposal.review-policy", { id: pol.id })}
                                                            className="font-mono text-primary hover:underline"
                                                            title="Abrir apólice"
                                                        >
                                                            {pol.number}
                                                        </Link>
                                                    ))}
                                                </div>
                                            ) : (
                                                "—"
                                            )}
                                        </td>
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
