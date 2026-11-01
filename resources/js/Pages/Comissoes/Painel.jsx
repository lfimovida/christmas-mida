import ComissoesLayout from "@/Layouts/ComissoesLayout";
import { Link, router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/Components/ui/button";
import { formatarCurrency } from "@/lib/format-currency";
import { periodLabel, processStateLabel } from "@/lib/commissionsDashboard";

// LF-1492 — painel de comissões pagas / por pagar: totais por mês (global, com
// filtro por cargo e por pessoa) e a lista de processos com o gerado, o pago e
// o que falta. O âmbito (toda a empresa / a estrutura) decide-o o servidor.

const fieldClass = "rounded-lg border border-neutral-300 px-3 py-2 text-sm";

export default function ComissoesPainel({
    auth,
    months = [],
    totals = { paid: 0, unpaid: 0 },
    processes = [],
    filters = {},
    roleOptions = [],
    people = [],
    canOpenStatements = false,
    scopeLabel = "",
}) {
    const [form, setForm] = useState({
        from: filters.from ?? "",
        to: filters.to ?? "",
        role: filters.role ?? "",
        user_id: filters.user_id ?? "",
    });

    const apply = (e) => {
        e.preventDefault();
        const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== "" && v !== null));
        router.get(route("commissions.dashboard"), query, { preserveScroll: true, preserveState: true });
    };

    const statementHref = (s) => route("commissions.financial", {
        user_id: s.user_id,
        start_date: `${s.period}-01`,
        end_date: `${s.period}-01`,
    });

    return (
        <ComissoesLayout auth={auth} news={false}>
            <div className="space-y-8">
                <div>
                    <h1 className="text-2xl font-black text-primary uppercase">Painel de comissões</h1>
                    <p className="text-sm text-neutral-700">{scopeLabel}. Valores dos extratos mensais: total líquido com acertos, como no recibo.</p>
                </div>

                <form onSubmit={apply} className="flex flex-wrap items-end gap-3 bg-white rounded-2xl p-4">
                    <label className="flex flex-col text-sm">
                        De
                        <input type="month" value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} className={fieldClass} />
                    </label>
                    <label className="flex flex-col text-sm">
                        Até
                        <input type="month" value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} className={fieldClass} />
                    </label>
                    <label className="flex flex-col text-sm">
                        Cargo
                        <select value={form.role} onChange={(e) => setForm({ ...form, role: e.target.value })} className={fieldClass}>
                            <option value="">Todos</option>
                            {roleOptions.map((r) => <option key={r.value} value={r.value}>{r.label}</option>)}
                        </select>
                    </label>
                    <label className="flex flex-col text-sm">
                        Pessoa
                        <select value={form.user_id ?? ""} onChange={(e) => setForm({ ...form, user_id: e.target.value })} className={fieldClass}>
                            <option value="">Todas</option>
                            {people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                        </select>
                    </label>
                    <Button type="submit" size="sm">Aplicar</Button>
                </form>

                <section className="bg-white rounded-2xl p-4 space-y-4" aria-labelledby="painel-mes">
                    <h2 id="painel-mes" className="text-lg font-bold text-primary">Por mês</h2>
                    <div className="flex flex-wrap gap-6">
                        <p><span className="text-sm text-neutral-700">Pago no período</span><br /><strong className="text-xl" data-testid="total-paid">{formatarCurrency(totals.paid)}</strong></p>
                        <p><span className="text-sm text-neutral-700">Por pagar no período</span><br /><strong className="text-xl" data-testid="total-unpaid">{formatarCurrency(totals.unpaid)}</strong></p>
                    </div>
                    {months.length === 0 ? (
                        <p className="text-neutral-700">Sem extratos neste período.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left border-b">
                                        <th className="py-2 pr-4">Mês</th>
                                        <th className="py-2 pr-4 text-right">Pago</th>
                                        <th className="py-2 pr-4 text-right">Extratos pagos</th>
                                        <th className="py-2 pr-4 text-right">Por pagar</th>
                                        <th className="py-2 text-right">Extratos por pagar</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {months.map((m) => (
                                        <tr key={m.period} className="border-b last:border-0">
                                            <td className="py-2 pr-4">{periodLabel(m.period)}</td>
                                            <td className="py-2 pr-4 text-right">{formatarCurrency(m.paid_total)}</td>
                                            <td className="py-2 pr-4 text-right">{m.paid_count}</td>
                                            <td className="py-2 pr-4 text-right">{formatarCurrency(m.unpaid_total)}</td>
                                            <td className="py-2 text-right">{m.unpaid_count}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="bg-white rounded-2xl p-4 space-y-4" aria-labelledby="painel-processo">
                    <h2 id="painel-processo" className="text-lg font-bold text-primary">Por processo (crédito)</h2>
                    {processes.length === 0 ? (
                        <p className="text-neutral-700">Sem processos com comissão neste período.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left border-b">
                                        <th className="py-2 pr-4">Processo</th>
                                        <th className="py-2 pr-4">Estado</th>
                                        <th className="py-2 pr-4 text-right">Gerado</th>
                                        <th className="py-2 pr-4 text-right">Pago</th>
                                        <th className="py-2 pr-4 text-right">Falta</th>
                                        <th className="py-2">Extratos</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {processes.map((p) => (
                                        <tr key={p.number} className="border-b last:border-0 align-top">
                                            <td className="py-2 pr-4">
                                                {p.proposal_id
                                                    ? <Link href={route("process.detail.by-id", p.proposal_id)} className="text-primary underline">{p.number}</Link>
                                                    : p.number}
                                            </td>
                                            <td className="py-2 pr-4">{processStateLabel(p.state)}</td>
                                            <td className="py-2 pr-4 text-right">{formatarCurrency(p.generated)}</td>
                                            <td className="py-2 pr-4 text-right">{formatarCurrency(p.paid)}</td>
                                            <td className="py-2 pr-4 text-right">{formatarCurrency(p.unpaid)}</td>
                                            <td className="py-2">
                                                <ul className="space-y-1">
                                                    {p.statements.map((s) => (
                                                        <li key={`${s.commission_id}-${s.type}`}>
                                                            {canOpenStatements
                                                                ? <Link href={statementHref(s)} className="text-primary underline">{s.user_name} · {periodLabel(s.period)}</Link>
                                                                : <span>{s.user_name} · {periodLabel(s.period)}</span>}
                                                            {" "}· {formatarCurrency(s.amount)} · {s.paid ? "pago" : "por pagar"}
                                                        </li>
                                                    ))}
                                                </ul>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </ComissoesLayout>
    );
}
