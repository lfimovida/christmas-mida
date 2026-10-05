import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useMemo, useState } from "react";
import { Link } from "@inertiajs/react";
import { FaBirthdayCake } from "react-icons/fa";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

const fmtDate = (d) => {
    if (!d) return "—";
    try {
        return new Date(d).toLocaleDateString("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" });
    } catch {
        return d;
    }
};

export default function Anniversaries({ auth, clients = [], leadDays = 7, windowDays = 15, canSeeAll = false, showOwner = false, initialSearch = "" }) {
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
            <div className="mt-10 bg-white rounded-2xl rounded-tr-none p-8">
                <div className="flex flex-wrap items-center justify-between gap-4 mb-6">
                    <div className="flex items-center gap-3">
                        <FaBirthdayCake className="text-primary" size={28} />
                        <div>
                            <p className="text-neutral-800 font-medium">
                                {filtered.length} aniversário(s) nos próximos {windowDays} dias
                            </p>
                            <p className="text-xs text-neutral-600">
                                Lembretes automáticos {leadDays} dia(s) antes e no próprio dia (fins de semana e
                                feriados antecipados para o dia útil anterior). Só aparecem clientes com apólice ativa e
                                data de nascimento registada.
                                {canSeeAll ? " A ver toda a empresa." : showOwner ? " A ver a sua equipa." : " A ver a sua carteira."}
                            </p>
                        </div>
                    </div>
                    <input
                        type="text"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Pesquisar cliente, NIF ou consultor..."
                        className={cn(fieldClass(), "w-72")}
                    />
                </div>

                {filtered.length === 0 ? (
                    <p className="text-neutral-600 text-sm py-8 text-center">Sem aniversários no período.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <thead>
                                <tr className="bg-neutral-50 text-neutral-800 text-left">
                                    <th className="p-2 border">Cliente</th>
                                    <th className="p-2 border">NIF</th>
                                    <th className="p-2 border">Contacto</th>
                                    <th className="p-2 border">Aniversário</th>
                                    <th className="p-2 border text-center">Faz</th>
                                    <th className="p-2 border text-center">Faltam</th>
                                    {showOwner && <th className="p-2 border">Consultor</th>}
                                    <th className="p-2 border text-center">Apólices</th>
                                </tr>
                            </thead>
                            <tbody>
                                {filtered.map((c, idx) => (
                                    <tr key={`${c.owner_user_id}-${c.nif}-${idx}`} className="odd:bg-white even:bg-neutral-50">
                                        <td className="p-2 border font-medium">{c.name || "—"}</td>
                                        <td className="p-2 border font-mono">{c.nif || "—"}</td>
                                        <td className="p-2 border font-mono">{c.client_phone || "—"}</td>
                                        <td className="p-2 border">
                                            {fmtDate(c.next_birthday)}
                                            {c.is_weekend_or_holiday && (
                                                <span
                                                    className="ml-2 text-xs bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded-lg"
                                                    title={`Lembrete antecipado para ${fmtDate(c.observed_date)} (fim de semana ou feriado)`}
                                                >
                                                    lembrete {fmtDate(c.observed_date)}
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
                                        {showOwner && (
                                            <td className="p-2 border">
                                                {c.owner_name || "—"}
                                                {c.owner_phone && (
                                                    <div className="text-xs text-neutral-600 font-mono">{c.owner_phone}</div>
                                                )}
                                            </td>
                                        )}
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
