// LF-1140 — recibos ainda por pagar na Real Vida, com a referência Multibanco
// de cada um. Usado na ficha da apólice (um só contrato) e na página de dívida
// de cancelados do consultor (showPolicy: várias apólices).
//
// Quem vê o quê decide-o o servidor (App\Support\PolicyMbReceipts + o portão da
// página); este componente só desenha o que recebe.
import MbReference from "@/Components/MbReference";

const fmtMoney = (v) =>
    v === null || v === undefined
        ? "—"
        : new Intl.NumberFormat("pt-PT", { style: "currency", currency: "EUR" }).format(Number(v) || 0);

// "2026-02-01" → "01/02/2026" sem passar por Date (sem fuso a mudar o dia).
const fmtDate = (d) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d ?? ""));
    return m ? `${m[3]}/${m[2]}/${m[1]}` : "—";
};

export default function MbReceiptsTable({ rows = [], showPolicy = false, emptyText = "Sem recibos por pagar na Real Vida." }) {
    if (rows.length === 0) {
        return <p className="text-neutral-600 text-sm">{emptyText}</p>;
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm border-collapse">
                <thead>
                    <tr className="border-b text-left">
                        {showPolicy && <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Apólice</th>}
                        {showPolicy && <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Tomador</th>}
                        <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Recibo</th>
                        <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Situação</th>
                        <th scope="col" className="py-2 px-3 font-medium text-neutral-700 text-right">Valor</th>
                        <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Vencimento</th>
                        <th scope="col" className="py-2 px-3 font-medium text-neutral-700">Referência MB</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r) => (
                        <tr key={`${r.report}|${r.policy_number ?? ""}|${r.receipt_number}`} className="border-b last:border-0">
                            {showPolicy && <td className="py-2 px-3 font-mono">{r.policy_number || "—"}</td>}
                            {showPolicy && <td className="py-2 px-3">{r.holder_name || "—"}</td>}
                            <td className="py-2 px-3 font-mono">{r.receipt_number}</td>
                            <td className="py-2 px-3">{r.report_label}</td>
                            <td className="py-2 px-3 text-right whitespace-nowrap">{fmtMoney(r.amount)}</td>
                            <td className="py-2 px-3 whitespace-nowrap">{fmtDate(r.due_date)}</td>
                            <td className="py-2 px-3">
                                <MbReference entity={r.entity_mb} reference={r.reference_mb} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
