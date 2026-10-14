import { costLabel, costRows, reconciliationRows, limitRows, reconciliationLabel, reconciliationTotals, creditRows } from "@/lib/midaMeetingFinance";

export default function MeetingCosts({ finance, title = "Estimativa de custos" }) {
    if (!finance) return null;
    const rows = costRows(finance);
    const reconciliation = reconciliationRows(finance);
    const limits = limitRows(finance);
    const reconciliationTotalsRows = reconciliationTotals(finance);
    const credits = creditRows(finance);
    const reconciliationData = finance.reconciliation;

    return (
        <section className="bg-white rounded-lg shadow-sm p-5 mb-6" aria-label={title}>
            <h2 className="text-lg font-bold text-primary mb-3">{title}</h2>
            <p className="text-sm text-gray-600 mb-3">
                {costLabel(finance.cost_status)}
                {finance.from && finance.until ? ` · ${finance.from.slice(0, 10)} a ${finance.until.slice(0, 10)} (UTC)` : ""}
            </p>
            {(finance.incomplete || finance.unknown?.length > 0) && (
                <p className="text-sm text-amber-800 mb-3">
                    Métricas ou preços incompletos. Os valores conhecidos não representam o custo total.
                </p>
            )}
            <dl className="text-sm space-y-2">
                {rows.map((row) => (
                    <div key={row.key} className="flex justify-between gap-4">
                        <dt className="text-gray-600">{row.label}</dt>
                        <dd className="text-gray-900 text-right">{row.value}</dd>
                    </div>
                ))}
            </dl>
            <dl className="text-sm font-semibold mt-4 space-y-1">
                {Object.entries(finance.totals || {}).map(([currency, amount]) => (
                    <div key={currency} className="flex justify-between gap-4">
                        <dt>{finance.unknown?.length || finance.incomplete ? "Subtotal conhecido" : "Total"} ({currency})</dt>
                        <dd>{amount} {currency}</dd>
                    </div>
                ))}
            </dl>
            {Object.keys(finance.totals || {}).length === 0 && (
                <p className="text-sm text-gray-500 mt-3">Custo desconhecido.</p>
            )}
            {finance.reconciliation && (
                <div className="mt-5 border-t pt-4" aria-label="Reconciliação financeira">
                    <h3 className="font-semibold text-gray-900">Reconciliação de faturas sintéticas</h3>
                    <p className="text-sm text-gray-600 mt-1">Estado: {reconciliationLabel(reconciliationData.status)} ({reconciliationData.persisted ? "persistido" : "pendente de persistência"}). Dados sintéticos; valores não atribuídos permanecem separados.</p>
                    {reconciliationTotalsRows.map((total) => <div key={total.currency} className="grid grid-cols-2 gap-x-4 text-sm mt-2"><span>{total.currency} estimado: {total.estimated ?? "Desconhecido"}</span><span>Faturado: {total.invoiced ?? "Desconhecido"}</span><span>Diferença: {total.difference ?? "Desconhecido"}</span><span>Não atribuído: {total.unallocated ?? "Desconhecido"}</span></div>)}
                    {reconciliation.map((row) => (
                        <div key={row.key} className="mt-3 border rounded p-3 text-sm">
                            <div className="font-medium">{row.label} · {row.period} · {row.status}</div>
                            <div className="grid grid-cols-2 gap-x-4 gap-y-1 mt-2 text-gray-700">
                                <span>Estimado: {row.estimated}</span><span>Faturado: {row.invoiced}</span>
                                <span>Diferença: {row.difference}</span><span>Não atribuído: {row.unallocated}</span>
                            </div>
                            {row.incomplete && <div className="text-amber-800 mt-2">Utilização ou preço incompleto.</div>}
                            {row.usage.map((usage, i) => <p key={i} className="text-gray-700 mt-2">
                                {usage.scope} ({usage.unit}): observado {usage.observed}; estimado {usage.estimated}; faturável {usage.billable}; faturado {usage.billed}.
                                {!usage.complete && " Informação incompleta."}
                            </p>)}
                            {row.reasons.length > 0 && <div className="text-gray-600 mt-1">Motivos: {row.reasons.join(", ")}</div>}
                            {row.periodMismatch && <div className="text-gray-600 mt-1">Valor agregado de outro período; não incluído nos totais do período selecionado.</div>}
                        </div>
                    ))}
                    {reconciliation.length === 0 && <p className="text-sm text-gray-500 mt-2">Sem linhas de reconciliação.</p>}
                </div>
            )}
            {limits.length > 0 && (
                <div className="mt-5 border-t pt-4" aria-label="Limites financeiros">
                    <h3 className="font-semibold text-gray-900">Limites financeiros</h3>
                    {limits.map((limit) => <p key={limit.key} className="text-sm text-gray-700 mt-2">{limit.label}: {limit.value} / limite {limit.threshold} ({limit.status})</p>)}
                    <p className="text-xs text-gray-500 mt-2">Alertas desativados; nenhuma notificação é enviada.</p>
                </div>
            )}
            {reconciliationData && (
                <div className="mt-5 border-t pt-4 text-sm" aria-label="Alertas financeiros"><h3 className="font-semibold text-gray-900">Limites e alertas</h3><p className="text-gray-600 mt-1">Entrega desativada; histórico de alertas: {reconciliationData.alerts?.count || 0}. Nenhum email é enviado.</p></div>
            )}
            {finance.history && (
                <div className="mt-5 border-t pt-4 text-sm" aria-label="Histórico financeiro">
                    <h3 className="font-semibold text-gray-900">Histórico financeiro sintético</h3>
                    <p className="text-gray-600 mt-1">Últimos {finance.history.limit} cálculos e eventos do período. Gestão financeira pendente de aprovação.</p>
                    {finance.history.calculations.map((entry, i) => <p key={i} className="mt-2">
                        {entry.calculated_at} · {reconciliationLabel(entry.status)}
                        {Object.entries(entry.totals).map(([currency, total]) => ` · ${currency}: estimado ${total.estimated ?? "Desconhecido"}, faturado ${total.invoiced ?? "Desconhecido"}, diferença ${total.difference ?? "Desconhecido"}`)}
                    </p>)}
                    {finance.history.alerts.map((event, i) => <p key={i} className="mt-2">
                        {event.created_at} · Limite {event.status === "reached" ? "atingido" : "ultrapassado"} · {event.basis === "invoiced" ? "Faturado" : "Estimado"} ({event.currency}): {event.amount ?? "Desconhecido"} / {event.threshold ?? "Desconhecido"}.
                        {event.incomplete && " Base incompleta."} Entrega desativada; preparações registadas: {event.attempts}.
                    </p>)}
                    {finance.history.calculations.length === 0 && finance.history.alerts.length === 0 && <p className="text-gray-500 mt-2">Sem histórico persistido neste período.</p>}
                </div>
            )}
            {(credits.length > 0 || reconciliationData) && (
                <div className="mt-5 border-t pt-4" aria-label="Créditos de utilização">
                    <h3 className="font-semibold text-gray-900">Horas e créditos de utilização</h3>
                    {credits.length === 0 && <p className="text-sm text-gray-700 mt-2">Saldo do fornecedor indisponível; não há saldo real confirmado.</p>}
                    {credits.map((credit) => <p key={credit.key} className="text-sm text-gray-700 mt-2">{credit.provider} · {credit.service}: saldo {credit.balance ?? "indisponível"} ({credit.balanceLabel}); concedido {credit.granted ?? "desconhecido"} {credit.unit || ""}, elegível {credit.eligible ?? "desconhecido"}, restante {credit.remaining ?? "desconhecido"}; observado {credit.observed ?? "desconhecido"}, faturável {credit.billable ?? "desconhecido"}, estimado {credit.estimated ?? "desconhecido"}, pay-as-you-go {credit.pay_as_you_go ?? "desconhecido"} {credit.unit || ""}. Validade: {credit.from ?? "?"} a {credit.until ?? "?"}. {credit.conditions || ""}</p>)}
                </div>
            )}
            <p className="text-xs text-gray-500 mt-3">
                As estimativas usam as versões de tarifas guardadas em cada cálculo. Não representam uma fatura.
            </p>
        </section>
    );
}
