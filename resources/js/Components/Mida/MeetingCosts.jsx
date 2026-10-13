import { costLabel, costRows } from "@/lib/midaMeetingFinance";

export default function MeetingCosts({ finance, title = "Estimativa de custos" }) {
    if (!finance) return null;
    const rows = costRows(finance);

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
            <p className="text-xs text-gray-500 mt-3">
                As estimativas usam as versões de tarifas guardadas em cada cálculo. Não representam uma fatura.
            </p>
        </section>
    );
}
