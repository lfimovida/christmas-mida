import ComissoesLayout from "@/Layouts/ComissoesLayout";
import { Link, router } from "@inertiajs/react";
import { Fragment, useState } from "react";
import { Button } from "@/Components/ui/button";
import { formatarCurrency } from "@/lib/format-currency";
import { periodLabel } from "@/lib/commissionsDashboard";

// LF-1651 — «Comissões a guardar»: o dinheiro que a empresa tem de ter de lado,
// acumulado até ao mês escolhido. As contas são do servidor
// (App\Support\CommissionSavings); a página só mostra.

const fieldClass = "rounded-lg border border-neutral-300 px-3 py-2 text-sm";
const num = "py-2 pr-4 text-right whitespace-nowrap";

const COLUMNS = [
    ["pending_receipt", "Falta recibo"],
    ["pending_payment", "Recibo entregue, por pagar"],
    ["opening_credit", "Saldo anterior (crédito)"],
    ["overdue_total", "Total em atraso"],
    ["retention_fund", "Fundo de retenção"],
    ["to_keep", "Total a guardar"],
];

export default function ComissoesAGuardar({ auth, month = "", rows = [], totals = {}, series = [], seriesCaveat = "", today = "" }) {
    const [selected, setSelected] = useState(month);
    const [open, setOpen] = useState(null);

    const apply = (e) => {
        e.preventDefault();
        router.get(route("commissions.savings"), selected ? { mes: selected } : {}, { preserveScroll: true });
    };

    return (
        <ComissoesLayout auth={auth} news={false} documentTitle="Comissões a guardar">
            <div className="space-y-8">
                <div>
                    <h1 className="text-2xl font-black text-primary uppercase">Comissões a guardar</h1>
                    <p className="text-sm text-neutral-700">
                        Acumulado até {periodLabel(month)}, inclusive. Valores dos extratos: total líquido com acertos, como no recibo e no painel de comissões.
                    </p>
                </div>

                <form onSubmit={apply} className="flex flex-wrap items-end gap-3 bg-white rounded-2xl p-4">
                    <label className="flex flex-col text-sm">
                        Até ao mês
                        <input type="month" value={selected} onChange={(e) => setSelected(e.target.value)} className={fieldClass} />
                    </label>
                    <Button type="submit" size="sm">Aplicar</Button>
                    <a href={route("commissions.savings.export", { mes: month })} className="text-primary underline font-semibold text-sm">
                        Exportar Excel
                    </a>
                </form>

                <section className="bg-white rounded-2xl p-4 space-y-4" aria-labelledby="a-guardar-totais">
                    <h2 id="a-guardar-totais" className="text-lg font-bold text-primary">Total global hoje{today ? ` (${today})` : ""}, acumulado até {periodLabel(month)}</h2>
                    <div className="flex flex-wrap gap-6">
                        <p><span className="text-sm text-neutral-700">Comissões em atraso</span><br /><strong className="text-xl" data-testid="total-overdue">{formatarCurrency(totals.overdue_total ?? 0)}</strong></p>
                        <p><span className="text-sm text-neutral-700">Fundo de retenção (cancelados)</span><br /><strong className="text-xl" data-testid="total-retention">{formatarCurrency(totals.retention_fund ?? 0)}</strong></p>
                        <p><span className="text-sm text-neutral-700">Total a guardar hoje</span><br /><strong className="text-xl" data-testid="total-to-keep">{formatarCurrency(totals.to_keep ?? 0)}</strong></p>
                        <p><span className="text-sm text-neutral-700">Dívida de cancelados (deve o consultor)</span><br /><strong className="text-xl" data-testid="total-debt">{formatarCurrency(totals.cancellation_debt ?? 0)}</strong></p>
                    </div>
                    <ul className="text-xs text-neutral-700 list-disc pl-5 space-y-1">
                        <li>Em atraso: extratos «Pendente de Recibo» (falta recibo) e «Pendente de Pagamento» (recibo entregue, por pagar) até ao mês, mais o saldo de antes da plataforma que a empresa deve ao consultor.</li>
                        <li>O estado é o de hoje: um extrato desse período já pago depois deixa de contar.</li>
                        <li>Fundo de retenção: saldo inicial mais as retenções dos extratos até ao mês.</li>
                        <li>A dívida de cancelados é dinheiro que o consultor deve à empresa: mostra-se à parte e não entra no total a guardar.</li>
                    </ul>
                </section>

                <section className="bg-white rounded-2xl p-4 space-y-4" aria-labelledby="a-guardar-pessoas">
                    <h2 id="a-guardar-pessoas" className="text-lg font-bold text-primary">Por pessoa ({totals.people ?? 0})</h2>
                    {rows.length === 0 ? (
                        <p className="text-neutral-700">Nada a guardar até este mês.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left border-b">
                                        <th className="py-2 pr-4">Código</th>
                                        <th className="py-2 pr-4">Nome</th>
                                        {COLUMNS.map(([key, label]) => <th key={key} className={num}>{label}</th>)}
                                        <th className={num}>Dívida de cancelados</th>
                                        <th className="py-2">Meses</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((r) => {
                                        const months = Object.entries(r.months ?? {});
                                        return (
                                            <Fragment key={r.user_id}>
                                                <tr className="border-b align-top">
                                                    <td className="py-2 pr-4">{r.agent_code ?? "—"}</td>
                                                    <td className="py-2 pr-4">
                                                        <Link href={route("cancellation-debt.page", r.user_id)} className="text-primary underline">{r.name}</Link>
                                                    </td>
                                                    {COLUMNS.map(([key]) => <td key={key} className={num}>{formatarCurrency(r[key])}</td>)}
                                                    <td className={num}>{formatarCurrency(r.cancellation_debt)}</td>
                                                    <td className="py-2">
                                                        {months.length > 0 && (
                                                            <button type="button" className="text-primary underline" aria-expanded={open === r.user_id}
                                                                onClick={() => setOpen(open === r.user_id ? null : r.user_id)}>
                                                                {open === r.user_id ? "Esconder" : `Ver (${months.length})`}
                                                            </button>
                                                        )}
                                                    </td>
                                                </tr>
                                                {open === r.user_id && (
                                                    <tr className="border-b bg-neutral-50">
                                                        <td colSpan={COLUMNS.length + 4} className="py-2 px-4">
                                                            <ul className="flex flex-wrap gap-x-6 gap-y-1">
                                                                {months.map(([period, value]) => (
                                                                    <li key={period}>{periodLabel(period)}: {formatarCurrency(value)}</li>
                                                                ))}
                                                            </ul>
                                                        </td>
                                                    </tr>
                                                )}
                                            </Fragment>
                                        );
                                    })}
                                    <tr className="font-bold border-t-2">
                                        <td className="py-2 pr-4" />
                                        <td className="py-2 pr-4">Total</td>
                                        {COLUMNS.map(([key]) => <td key={key} className={num}>{formatarCurrency(totals[key] ?? 0)}</td>)}
                                        <td className={num}>{formatarCurrency(totals.cancellation_debt ?? 0)}</td>
                                        <td />
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="bg-white rounded-2xl p-4 space-y-4" aria-labelledby="a-guardar-meses">
                    <h2 id="a-guardar-meses" className="text-lg font-bold text-primary">Acumulado mês a mês</h2>
                    <p className="text-sm font-semibold text-warning" data-testid="series-caveat">{seriesCaveat}</p>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left border-b">
                                    <th className="py-2 pr-4">Até ao mês</th>
                                    <th className={num}>Total em atraso</th>
                                    <th className={num}>Fundo de retenção</th>
                                    <th className={num}>Total a guardar</th>
                                    <th className={num}>Dívida de cancelados</th>
                                </tr>
                            </thead>
                            <tbody>
                                {[...series].reverse().map((s) => (
                                    <tr key={s.period} className="border-b last:border-0">
                                        <td className="py-2 pr-4">{periodLabel(s.period)}</td>
                                        <td className={num}>{formatarCurrency(s.overdue_total)}</td>
                                        <td className={num}>{formatarCurrency(s.retention_fund)}</td>
                                        <td className={num}>{formatarCurrency(s.to_keep)}</td>
                                        <td className={num}>{formatarCurrency(s.cancellation_debt)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </ComissoesLayout>
    );
}
