import { Link } from "@inertiajs/react";
import { costLabel, costRows, reconciliationRows, limitRows, reconciliationLabel, reconciliationTotals, creditRows, monthStatus, monthStatusLabel, formatMoney, humanLabel, formatQuantity, monthLabel, financeDate } from "@/lib/midaMeetingFinance";

export default function MeetingCosts({ finance, title = "Estimativa de custos", compact = false, financeLink = false, dashboard = false, embedded = false }) {
    if (!finance) return null;
    const status = monthStatus(finance);
    const totals = Object.entries(finance.totals || {});
    const subtotal = totals.map(([currency, amount]) => formatMoney(amount, currency)).join(" · ") || "Desconhecido";
    const warning = status === "partial" ? "Há consumos ou preços incompletos. O subtotal conhecido não representa o custo total." : "Não há dados suficientes para determinar o custo.";
    if (compact) return (
        <section className="bg-white rounded-lg shadow-sm p-5 mb-6" aria-label={title}>
            <div className="flex flex-wrap justify-between items-start gap-4"><div><h2 className="text-lg font-bold text-primary">{title}</h2><p className="text-sm text-neutral-500 mt-1">{monthLabel(finance.from)} (UTC)</p></div><span className="rounded-full bg-neutral-50 px-3 py-1 text-xs font-semibold">{monthStatusLabel(status)}</span></div>
            <p className="text-sm text-neutral-600 mt-4">Subtotal de custos conhecidos</p><p className="text-2xl font-semibold text-primary mt-1">{subtotal}</p>
            {status !== "complete" && <p className="text-sm text-amber-800 mt-3">{warning}</p>}
            {financeLink && <Link href={route("mida-meetings.finance")} className="inline-block text-sm text-accent underline mt-4">Abrir painel financeiro detalhado</Link>}
        </section>
    );

    const rows = costRows(finance), reconciliation = reconciliationRows(finance), limits = limitRows(finance);
    const reconciledTotals = reconciliationTotals(finance), credits = creditRows(finance);
    const data = finance.reconciliation, history = finance.history;
    const confirmedRecall = credits.filter((credit) => credit.provider === "recall" && ["synthetic_confirmed", "confirmed"].includes(credit.balance_status));
    const cards = [
        { title: "Custo estimado conhecido", value: subtotal, note: monthStatusLabel(status) },
        { title: "Faturação importada", value: reconciledTotals.map((total) => formatMoney(total.invoiced, total.currency)).join(" · ") || "Desconhecida", note: "Valores importados; a cobertura pode ser incompleta." },
        { title: "Limite mensal", value: limits.map((limit) => formatMoney(limit.threshold, limit.currency)).join(" · ") || "Sem limite configurado", note: limits.map((limit) => `${limit.status} · base: ${limit.label}`).join("; ") },
        { title: "Créditos Recall", value: confirmedRecall.map((credit) => formatQuantity(credit.balance, credit.unit)).join(" · ") || "Sem saldo confirmado", note: confirmedRecall.map((credit) => `Saldo comunicado (${credit.balanceLabel}); restante: ${formatQuantity(credit.remaining, credit.unit)}`).join("; ") },
        { title: "Reconciliação", value: data ? reconciliationLabel(data.status) : "Sem dados", note: data ? (data.persisted ? "Cálculo guardado" : "Pré-visualização não guardada. O estado acima descreve os dados disponíveis.") : "" },
    ];
    return (
        <section className={embedded ? "mb-6" : "bg-white rounded-lg shadow-sm p-5 mb-6"} aria-label={title}>
            <h2 className="text-lg font-bold text-primary">{title}</h2><p className="text-sm text-neutral-500 mt-1 mb-5">{finance.from ? `${monthLabel(finance.from)} (UTC) · ` : ""}{costLabel(finance.cost_status)}</p>
            <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-4" aria-label="Indicadores financeiros">{cards.filter((_, index) => dashboard || index === 0).map((card) => <div key={card.title} className="rounded-lg border p-4"><h3 className="text-sm text-neutral-600">{card.title}</h3><p className="text-xl font-semibold text-primary mt-2">{card.value}</p>{card.note && <p className="text-xs text-neutral-500 mt-2">{card.note}</p>}</div>)}</div>
            {status !== "complete" && <p className="text-sm text-amber-800 rounded-lg bg-amber-50 p-3 mt-5">{warning}</p>}

            <details className="border-t mt-6 pt-4" open><summary className="font-semibold text-primary cursor-pointer">Consumo e custos por fornecedor</summary>
                <dl className="text-sm mt-4 space-y-3">{rows.map((row) => <div key={row.key} className="flex flex-wrap justify-between gap-2"><dt className="text-neutral-600">{row.label}</dt><dd className="text-neutral-900">{row.value}</dd></div>)}</dl>
                {!rows.length && <p className="text-sm text-neutral-500 mt-3">Ainda sem dados de consumo.</p>}
            </details>

            {data && <div className="mt-6 border-t pt-4" aria-label="Reconciliação financeira"><h3 className="font-semibold text-primary">Reconciliação</h3><p className="text-sm text-neutral-600 mt-2">Estado: {reconciliationLabel(data.status)}. Valores não atribuídos a reuniões permanecem separados.</p>
                <div className="overflow-x-auto mt-4"><table className="w-full text-sm text-left"><thead><tr className="border-b text-neutral-600">{["Moeda", "Estimativa conhecida", "Faturação", "Diferença", "Não atribuído"].map((label) => <th key={label} className="p-2 font-medium">{label}</th>)}</tr></thead><tbody>{reconciledTotals.map((total) => <tr key={total.currency} className="border-b"><td className="p-2">{total.currency}</td>{["estimated", "invoiced", "difference", "unallocated"].map((field) => <td key={field} className="p-2">{formatMoney(total[field], total.currency)}</td>)}</tr>)}</tbody></table></div>
                {reconciliation.map((row) => <div key={row.key} className="rounded-lg border p-4 mt-4 text-sm"><h4 className="font-semibold">{row.label} · {row.status}</h4><p className="text-xs text-neutral-500 mt-1">{row.period}</p>
                    <div className="grid sm:grid-cols-2 gap-2 mt-3"><span>Estimado: {formatMoney(row.estimated, row.currency)}</span><span>Faturado: {formatMoney(row.invoiced, row.currency)}</span><span>Diferença: {formatMoney(row.difference, row.currency)}</span><span>Não atribuído: {formatMoney(row.unallocated, row.currency)}</span></div>
                    {row.incomplete && <p className="text-amber-800 mt-3">Utilização ou preço incompleto.</p>}
                    {row.usage.map((usage, i) => <p key={i} className="text-neutral-600 mt-2">{usage.scope}: observado {usage.observed}; estimado {usage.estimated}; faturável {usage.billable}; faturado {usage.billed}.{!usage.complete && " Informação incompleta."}</p>)}
                    {row.reasons.length > 0 && <p className="text-neutral-600 mt-2">Motivos: {row.reasons.join("; ")}</p>}
                    {row.periodMismatch && <p className="text-neutral-600 mt-2">Valor agregado de outro período; não incluído nos totais do período selecionado.</p>}
                </div>)}{!reconciliation.length && <p className="text-sm text-neutral-500 mt-3">Sem linhas de reconciliação.</p>}
            </div>}

            {(dashboard || data || history) && <div className="mt-6 border-t pt-4" aria-label="Limites e alertas"><h3 className="font-semibold text-primary">Limites e alertas</h3>
                {limits.map((limit) => <p key={limit.key} className="text-sm text-neutral-700 mt-3">Consumo considerado ({limit.label}): {formatMoney(limit.value, limit.currency)} / limite {formatMoney(limit.threshold, limit.currency)} · {limit.status}.</p>)}
                {data && <p className="text-sm text-neutral-600 mt-3">Alertas registados: {data.alerts?.count ?? 0}. Entrega desativada; nenhuma notificação é enviada.</p>}
                <p className="text-xs text-neutral-500 mt-2">A preparação de um alerta não significa que tenha sido enviado.</p>
            </div>}

            {history && <div className="mt-6 border-t pt-4 text-sm" aria-label="Histórico financeiro"><h3 className="font-semibold text-primary">Histórico financeiro</h3><p className="text-xs text-neutral-500 mt-2">Até {history.limit} cálculos e eventos guardados neste período.</p>
                {(history.calculations || []).map((entry, i) => <div key={`calculation-${i}`} className="border-b py-3"><p className="font-medium">{financeDate(entry.calculated_at)} · Reconciliação · {reconciliationLabel(entry.status)}</p>{Object.entries(entry.totals || {}).map(([currency, total]) => <p key={currency} className="text-neutral-600 mt-1">Estimativa: {formatMoney(total.estimated, currency)} · Faturação: {formatMoney(total.invoiced, currency)} · Diferença: {formatMoney(total.difference, currency)}</p>)}</div>)}
                {(history.alerts || []).map((event, i) => <div key={`alert-${i}`} className="border-b py-3"><p className="font-medium">{financeDate(event.created_at)} · Alerta de limite {event.status === "reached" ? "atingido" : "ultrapassado"}</p><p className="text-neutral-600 mt-1">{event.basis === "invoiced" ? "Faturado" : "Estimado"}: {formatMoney(event.amount, event.currency)} / {formatMoney(event.threshold, event.currency)}.{event.incomplete && " Base incompleta."}</p><p className="text-xs text-neutral-500 mt-1">Preparações registadas: {event.attempts ?? 0}. {event.delivery === "sent" ? "Envio registado no histórico." : "Sem envio; entrega desativada."}</p></div>)}
                {!(history.calculations || []).length && !(history.alerts || []).length && <p className="text-neutral-500 mt-3">Sem histórico guardado neste período.</p>}
            </div>}

            {data && <div className="mt-6 border-t pt-4" aria-label="Créditos de utilização"><h3 className="font-semibold text-primary">Horas e créditos de utilização</h3>
                {!credits.length && <p className="text-sm text-neutral-500 mt-3">Saldo do fornecedor indisponível; não há saldo confirmado.</p>}
                {credits.map((credit) => <div key={credit.key} className="rounded-lg border p-4 mt-3 text-sm"><h4 className="font-semibold">{humanLabel(credit.provider)} — {humanLabel(credit.service)}</h4><p className="text-xs text-neutral-500 mt-1">{credit.balanceLabel} · validade: {financeDate(credit.from, true)} a {financeDate(credit.until, true)} (fim exclusivo)</p>
                    <dl className="grid sm:grid-cols-2 gap-3 mt-4">{[["Créditos concedidos", "granted"], ["Utilização elegível", "eligible"], ["Saldo comunicado", "balance"], ["Saldo restante calculado", "remaining"]].map(([label, field]) => <div key={field}><dt className="text-neutral-500">{label}</dt><dd className="font-medium mt-1">{formatQuantity(credit[field], credit.unit)}</dd></div>)}</dl>
                    {credit.conditions && <p className="text-xs text-neutral-500 mt-3">{credit.conditions}</p>}
                </div>)}
            </div>}
            <p className="text-xs text-neutral-500 mt-5">As estimativas usam as versões de tarifas guardadas em cada cálculo. Não representam uma fatura.</p>
        </section>
    );
}
