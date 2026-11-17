import { Head, Link } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";

const STAGE_BAR = {
    novo: "bg-blue-400",
    contactado: "bg-indigo-400",
    qualificado: "bg-yellow-400",
    proposta: "bg-orange-400",
    ganho: "bg-green-500",
    perdido: "bg-red-400",
};

function StatCard({ label, value, hint }) {
    return (
        <div className="bg-white rounded-2xl border border-neutral-50 p-5">
            <div className="text-xs uppercase text-neutral-600 font-bold">{label}</div>
            <div className="mt-1 text-3xl font-black text-primary">{value}</div>
            {hint && <div className="mt-1 text-xs text-neutral-600">{hint}</div>}
        </div>
    );
}

export default function Report({ auth, stageCounts, summary, period, byConsultant, can }) {
    const maxStage = Math.max(1, ...stageCounts.map((s) => s.count));

    return (
        <AuthenticatedLayout user={auth.user} news={false}>
            <Head title="Leads — Relatório" />
            <div className="pt-4 sm:pt-6 lg:pt-10 px-4 sm:px-6 lg:px-12 xl:px-20 pb-10">
                <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div className="flex flex-col gap-y-1">
                        <h1 className="uppercase font-black text-2xl sm:text-3xl lg:text-4xl text-primary">
                            Relatório de Leads
                        </h1>
                        <span className="text-xs text-neutral-600">
                            {can?.seeAll ? "Todas as leads da L&F" : "As tuas leads e as da tua estrutura"}
                        </span>
                    </div>
                    <Link
                        href={route("leads.index")}
                        className="inline-flex items-center rounded-full border border-primary/20 px-4 py-2 text-sm font-semibold text-primary hover:bg-primary-light transition w-fit"
                    >
                        ← Voltar ao quadro
                    </Link>
                </div>

                {/* Summary tiles — same four KPI buckets as the dashboard Leads
                    tab (XD "KPIs Principais"), plus Perdidas and the rate. */}
                <div className="mt-6 grid grid-cols-2 lg:grid-cols-6 gap-3">
                    <StatCard label="Total de Leads" value={summary.total} />
                    <StatCard
                        label="Leads Novas (sem 1º contacto)"
                        value={summary.novas}
                    />
                    <StatCard label="Leads em Tratamento" value={summary.tratamento} />
                    <StatCard label="Leads Convertidas" value={summary.ganho} />
                    <StatCard label="Leads Perdidas" value={summary.perdido} />
                    <StatCard
                        label="Taxa de conversão"
                        value={`${summary.conversion_rate}%`}
                        hint="Convertidas / total"
                    />
                </div>

                <div className="mt-6 grid grid-cols-1 lg:grid-cols-2 gap-6">
                    {/* Funnel by stage */}
                    <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                        <span className="font-bold text-primary uppercase text-sm">Funil por etapa</span>
                        <div className="mt-4 flex flex-col gap-3">
                            {stageCounts.map((s) => (
                                <div key={s.status}>
                                    <div className="flex items-center justify-between text-sm mb-1">
                                        <span className="text-neutral-800 font-semibold">{s.label}</span>
                                        <span className="text-neutral-600">{s.count}</span>
                                    </div>
                                    <div className="h-3 rounded-full bg-neutral-50 overflow-hidden">
                                        <div
                                            className={`h-full rounded-full ${STAGE_BAR[s.status] || "bg-neutral-400"}`}
                                            style={{ width: `${(s.count / maxStage) * 100}%` }}
                                        />
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* Period */}
                    <div className="bg-white rounded-2xl border border-neutral-50 p-5">
                        <span className="font-bold text-primary uppercase text-sm">Por período</span>
                        <div className="mt-4 grid grid-cols-2 gap-3">
                            {["this_month", "last_30"].map((k) => (
                                <div key={k} className="rounded-2xl bg-neutral-50 border border-neutral-50 p-4">
                                    <div className="text-xs uppercase text-neutral-600 font-bold">
                                        {period[k].label}
                                    </div>
                                    <div className="mt-1 text-2xl font-black text-primary">{period[k].total}</div>
                                    <div className="mt-1 text-xs text-neutral-600">
                                        {period[k].ganho} ganha{period[k].ganho === 1 ? "" : "s"}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>

                {/* By consultant */}
                <div className="mt-6 bg-white rounded-2xl border border-neutral-50 p-5">
                    <span className="font-bold text-primary uppercase text-sm">Por consultor</span>
                    <div className="mt-4 overflow-x-auto">
                        <table className="min-w-full text-sm">
                            <thead className="text-left text-neutral-600 uppercase text-xs">
                                <tr>
                                    <th className="py-2 pr-4 font-bold">Consultor</th>
                                    <th className="py-2 pr-4 font-bold">Total</th>
                                    <th className="py-2 pr-4 font-bold">Ganhas</th>
                                    <th className="py-2 pr-4 font-bold">Conversão</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-neutral-50">
                                {byConsultant.map((r) => (
                                    <tr key={r.id}>
                                        <td className="py-2 pr-4 text-neutral-900 font-semibold">{r.name}</td>
                                        <td className="py-2 pr-4 text-neutral-700">{r.total}</td>
                                        <td className="py-2 pr-4 text-neutral-700">{r.ganho}</td>
                                        <td className="py-2 pr-4 text-neutral-700">{r.rate}%</td>
                                    </tr>
                                ))}
                                {byConsultant.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className="py-6 text-center text-neutral-600">
                                            Sem dados no período.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
