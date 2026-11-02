import ComissoesLayout from "@/Layouts/ComissoesLayout";
import { Button } from "@/Components/ui/button";
import { Link } from "@inertiajs/react";
import { useMemo, useState } from "react";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

// LF-1399 — comissões, pagamentos e carteira da estrutura de quem chefia (DE,
// DDJ, Coordenador Nacional). O servidor decide quem aparece
// (HierarchyFinanceScope); este ecrã só desenha o que recebe.

const formatCurrency = (value) =>
    new Intl.NumberFormat("pt-PT", { style: "currency", currency: "EUR" }).format(value || 0);

const monthLabel = (m) => `${String(m.month).padStart(2, "0")}/${m.year}`;

const STATUS_CLASS = {
    paid: "bg-green-50 text-green-800 border-green-200",
    "pending-payment": "bg-yellow-50 text-yellow-800 border-yellow-200",
    "pending-receipt": "bg-neutral-50 text-neutral-700 border-neutral-200",
    cancelled: "bg-red-50 text-red-800 border-red-200",
};

export default function Equipa({ auth, months = [], members = [], totals = {}, selectedUserId = null, scopeLabel }) {
    const [search, setSearch] = useState("");

    const filtered = useMemo(() => {
        const s = search.trim().toLowerCase();
        if (!s) return members;
        return members.filter(
            (m) =>
                m.name?.toLowerCase().includes(s) ||
                String(m.agent_code ?? "").includes(s) ||
                m.supervisor_name?.toLowerCase().includes(s)
        );
    }, [members, search]);

    const exportParams = selectedUserId ? { user_id: selectedUserId } : {};
    const latest = months[0];
    const latestTotals = latest ? totals.by_month?.[latest.key] : null;

    return (
        <ComissoesLayout auth={auth} news={true}>
            <div className="mb-6 bg-blue-50 border-2 border-blue-300 rounded-lg p-4">
                <h3 className="text-lg font-black text-blue-800 uppercase mb-1">Comissões da equipa</h3>
                <p className="text-sm text-blue-700">
                    {scopeLabel} Valor líquido de cada mês publicado, o estado do pagamento e o valor em carteira de
                    cada pessoa. Os meses ainda por publicar não aparecem.
                </p>
            </div>

            <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                <div className="bg-white rounded-lg p-4 border border-neutral-200">
                    <p className="text-sm text-neutral-700">Pessoas</p>
                    <p className="text-xl font-bold text-neutral-900">{totals.people ?? 0}</p>
                </div>
                <div className="bg-white rounded-lg p-4 border border-neutral-200">
                    <p className="text-sm text-neutral-700">Valor em carteira</p>
                    <p className="text-xl font-bold text-neutral-900">{formatCurrency(totals.wallet_value)}</p>
                </div>
                <div className="bg-white rounded-lg p-4 border border-neutral-200">
                    <p className="text-sm text-neutral-700">
                        Líquido {latest ? monthLabel(latest) : "do último mês"}
                    </p>
                    <p className="text-xl font-bold text-neutral-900">{formatCurrency(latestTotals?.net_amount)}</p>
                </div>
                <div className="bg-white rounded-lg p-4 border border-neutral-200">
                    <p className="text-sm text-neutral-700">Já pago {latest ? monthLabel(latest) : ""}</p>
                    <p className="text-xl font-bold text-neutral-900">{formatCurrency(latestTotals?.paid_amount)}</p>
                </div>
            </div>

            <div className="bg-white rounded-lg p-4 mb-6 shadow-sm flex flex-wrap gap-4 items-end justify-between">
                <div className="flex flex-wrap gap-4 items-end">
                    <div>
                        <label htmlFor="team-commissions-search" className="block text-sm font-medium text-neutral-800 mb-1">
                            Procurar
                        </label>
                        <input
                            id="team-commissions-search"
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Nome, código ou superior"
                            className={fieldClass()}
                        />
                    </div>
                    {selectedUserId && (
                        <Button variant="ghost" asChild>
                            <Link href={route("commissions.team")}>Ver a equipa toda</Link>
                        </Button>
                    )}
                </div>
                <Button variant="secondary" asChild>
                    <a href={route("commissions.team.export", exportParams)}>Exportar CSV</a>
                </Button>
            </div>

            {months.length === 0 && (
                <p className="mb-4 text-sm text-neutral-700">Ainda não há meses de comissões publicados.</p>
            )}

            <div className="bg-white rounded-lg shadow-sm overflow-x-auto">
                <table className="min-w-full text-sm">
                    <thead className="bg-neutral-50 text-left text-neutral-800">
                        <tr>
                            <th className="px-3 py-2 font-semibold">Pessoa</th>
                            <th className="px-3 py-2 font-semibold text-right">Carteira</th>
                            {months.map((m) => (
                                <th key={m.key} className="px-3 py-2 font-semibold text-right whitespace-nowrap">
                                    {monthLabel(m)}
                                </th>
                            ))}
                            <th className="px-3 py-2 font-semibold text-right">Total</th>
                        </tr>
                        <tr className="border-t border-neutral-200 text-neutral-900">
                            <th className="px-3 py-2 font-bold">Total da equipa</th>
                            <th className="px-3 py-2 font-bold text-right whitespace-nowrap">{formatCurrency(totals.wallet_value)}</th>
                            {months.map((m) => (
                                <th key={m.key} className="px-3 py-2 font-bold text-right whitespace-nowrap">
                                    {formatCurrency(totals.by_month?.[m.key]?.net_amount)}
                                </th>
                            ))}
                            <th className="px-3 py-2 font-bold text-right whitespace-nowrap">{formatCurrency(totals.net_amount)}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {filtered.map((member) => (
                            <tr key={member.id} className="border-t border-neutral-100">
                                <td className="px-3 py-2">
                                    <Link
                                        href={route("commissions.team", { user_id: member.id })}
                                        className="font-semibold text-neutral-900 hover:underline"
                                    >
                                        {member.name}
                                    </Link>
                                    <div className="text-xs text-neutral-600">
                                        {[member.role, member.agent_code && `Código ${member.agent_code}`, member.supervisor_name && `Superior: ${member.supervisor_name}`]
                                            .filter(Boolean)
                                            .join(" · ")}
                                    </div>
                                </td>
                                <td className="px-3 py-2 text-right whitespace-nowrap">{formatCurrency(member.wallet_value)}</td>
                                {months.map((m) => {
                                    const cell = member.months?.[m.key];
                                    return (
                                        <td key={m.key} className="px-3 py-2 text-right whitespace-nowrap">
                                            {cell ? (
                                                <div className="flex flex-col items-end gap-1">
                                                    <span>{formatCurrency(cell.net_amount)}</span>
                                                    <span
                                                        className={cn(
                                                            "rounded-full border px-2 text-xs",
                                                            STATUS_CLASS[cell.status] ?? STATUS_CLASS["pending-receipt"]
                                                        )}
                                                    >
                                                        {cell.status_label}
                                                    </span>
                                                </div>
                                            ) : (
                                                <span className="text-neutral-400">—</span>
                                            )}
                                        </td>
                                    );
                                })}
                                <td className="px-3 py-2 text-right font-semibold whitespace-nowrap">{formatCurrency(member.total_net)}</td>
                            </tr>
                        ))}
                        {filtered.length === 0 && (
                            <tr>
                                <td colSpan={months.length + 3} className="px-3 py-6 text-center text-neutral-600">
                                    Não há ninguém na sua estrutura para mostrar.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
        </ComissoesLayout>
    );
}
