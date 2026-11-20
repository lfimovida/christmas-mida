import ComissoesLayout from "@/Layouts/ComissoesLayout";
import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

const formatCurrency = (value) =>
    new Intl.NumberFormat("pt-PT", { style: "currency", currency: "EUR" }).format(value || 0);

export default function OverdueReport({ auth, report, totals, filters }) {
    const [startDate, setStartDate] = useState(filters?.start_date || "");
    const [endDate, setEndDate] = useState(filters?.end_date || "");
    const [search, setSearch] = useState("");
    const isFirstRender = useRef(true);

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        router.get(
            route("commissions.overdue"),
            { start_date: startDate || undefined, end_date: endDate || undefined },
            { preserveState: true, preserveScroll: true, replace: true }
        );
    }, [startDate, endDate]);

    const filtered = (report || []).filter((r) => {
        if (!search) return true;
        const s = search.toLowerCase();
        return (
            r.user_name.toLowerCase().includes(s) ||
            r.agent_code?.toString().includes(s) ||
            r.user_email.toLowerCase().includes(s)
        );
    });

    return (
        <ComissoesLayout auth={auth} news={true} documentTitle="Prémios em atraso">
            <div className="mb-6 bg-blue-50 border-2 border-blue-300 rounded-lg p-4">
                <h3 className="text-lg font-black text-blue-800 uppercase mb-1">
                    Pr&eacute;mios em atraso
                </h3>
                <p className="text-sm text-blue-700">
                    Valor dos pr&eacute;mios dos recibos em atraso, em cobran&ccedil;a, em anula&ccedil;&atilde;o ou anulados,
                    agregado por agente da ap&oacute;lice, a partir dos dados RVS importados. S&atilde;o valores de pr&eacute;mio,
                    n&atilde;o as comiss&otilde;es devidas aos agentes.
                </p>
            </div>

            {/* Totals Cards */}
            <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
                <div className="bg-yellow-50 rounded-lg p-4 border border-yellow-200">
                    <p className="text-sm text-yellow-700">Pr&eacute;mios em atraso</p>
                    <p className="text-xl font-bold text-yellow-900">{formatCurrency(totals?.overdue_amount)}</p>
                </div>
                <div className="bg-orange-50 rounded-lg p-4 border border-orange-200">
                    <p className="text-sm text-orange-700">Pr&eacute;mios em cobran&ccedil;a</p>
                    <p className="text-xl font-bold text-orange-900">{formatCurrency(totals?.in_collection_amount)}</p>
                </div>
                <div className="bg-red-50 rounded-lg p-4 border border-red-200">
                    <p className="text-sm text-red-700">Pr&eacute;mios em anula&ccedil;&atilde;o</p>
                    <p className="text-xl font-bold text-red-900">{formatCurrency(totals?.pending_cancellation_amount)}</p>
                </div>
                <div className="bg-neutral-50 rounded-lg p-4 border border-neutral-100">
                    <p className="text-sm text-neutral-800">Pr&eacute;mios anulados</p>
                    <p className="text-xl font-bold text-neutral-900">{formatCurrency(totals?.cancelled_amount)}</p>
                </div>
            </div>

            <div className="bg-white rounded-lg p-4 mb-6 shadow-sm">
                <p className="text-sm text-neutral-700 mb-1">Total de pr&eacute;mios dos estados apresentados: <span className="font-bold text-lg">{formatCurrency(totals?.total_amount)}</span></p>
                <p className="text-sm text-neutral-600">{totals?.agents_affected || 0} agentes nos estados apresentados</p>
            </div>

            {/* Filters */}
            <div className="bg-white rounded-lg p-4 mb-6 shadow-sm flex flex-wrap gap-4 items-end">
                <div>
                    <label className="block text-sm font-medium text-neutral-800 mb-1">Data In&iacute;cio</label>
                    <input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)}
                        className={fieldClass()} />
                </div>
                <div>
                    <label className="block text-sm font-medium text-neutral-800 mb-1">Data Fim</label>
                    <input type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)}
                        className={fieldClass()} />
                </div>
                <div className="flex-1">
                    <label className="block text-sm font-medium text-neutral-800 mb-1">Pesquisar</label>
                    <input type="text" value={search} onChange={(e) => setSearch(e.target.value)}
                        placeholder="Nome, email ou c&oacute;digo..." className={cn(fieldClass(), "w-full")} />
                </div>
            </div>

            {/* Table */}
            <div className="bg-white rounded-lg shadow-sm overflow-x-auto">
                <table className="min-w-full text-sm">
                    <thead className="bg-neutral-50 border-b">
                        <tr>
                            <th className="px-4 py-3 text-left font-medium text-neutral-700">Agente</th>
                            <th className="px-4 py-3 text-right font-medium text-yellow-700">Em Atraso</th>
                            <th className="px-4 py-3 text-right font-medium text-orange-700">Em Cobr.</th>
                            <th className="px-4 py-3 text-right font-medium text-red-700">Em Anul.</th>
                            <th className="px-4 py-3 text-right font-medium text-neutral-800">Anulados</th>
                            <th className="px-4 py-3 text-right font-medium text-neutral-900">Total de pr&eacute;mios</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-neutral-50">
                        {filtered.map((r) => (
                            <tr key={r.user_id} className="hover:bg-neutral-50">
                                <td className="px-4 py-3">
                                    <div className="font-medium">{r.user_name}</div>
                                    <div className="text-xs text-neutral-600">{r.agent_code} &middot; {r.user_email}</div>
                                </td>
                                <td className="px-4 py-3 text-right text-yellow-700">
                                    {r.overdue_count > 0 ? `${formatCurrency(r.overdue_amount)} (${r.overdue_count})` : "-"}
                                </td>
                                <td className="px-4 py-3 text-right text-orange-700">
                                    {r.in_collection_count > 0 ? `${formatCurrency(r.in_collection_amount)} (${r.in_collection_count})` : "-"}
                                </td>
                                <td className="px-4 py-3 text-right text-red-700">
                                    {r.pending_cancellation_count > 0 ? `${formatCurrency(r.pending_cancellation_amount)} (${r.pending_cancellation_count})` : "-"}
                                </td>
                                <td className="px-4 py-3 text-right text-neutral-800">
                                    {r.cancelled_count > 0 ? `${formatCurrency(r.cancelled_amount)} (${r.cancelled_count})` : "-"}
                                </td>
                                <td className="px-4 py-3 text-right font-bold">{formatCurrency(r.total_amount)}</td>
                            </tr>
                        ))}
                        {filtered.length === 0 && (
                            <tr>
                                <td colSpan="6" className="px-4 py-8 text-center text-neutral-600">
                                    Nenhum pr&eacute;mio em atraso encontrado
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
        </ComissoesLayout>
    );
}
