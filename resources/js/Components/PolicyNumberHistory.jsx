import { useState } from "react";
import { IoChevronDown, IoChevronUp } from "react-icons/io5";

function fmtDateTime(dateStr) {
    if (!dateStr) return "—";
    const d = new Date(String(dateStr).replace(" ", "T"));
    if (isNaN(d.getTime())) return "—";
    return d.toLocaleString("pt-PT", {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export default function PolicyNumberHistory({ numberHistory }) {
    const [open, setOpen] = useState(false);

    if (!numberHistory || numberHistory.length === 0) return null;

    return (
        <div className="mt-4 border border-neutral-100 rounded-2xl overflow-hidden">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="w-full flex items-center justify-between px-4 py-3 bg-neutral-50 hover:bg-neutral-100 transition-colors text-left"
            >
                <span className="text-sm font-semibold text-neutral-800">
                    Histórico de alterações ao número ({numberHistory.length} {numberHistory.length === 1 ? "alteração" : "alterações"})
                </span>
                {open ? (
                    <IoChevronUp className="text-neutral-600 shrink-0" />
                ) : (
                    <IoChevronDown className="text-neutral-600 shrink-0" />
                )}
            </button>

            {open && (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="text-xs text-neutral-600 uppercase bg-neutral-50 border-b border-neutral-100">
                            <tr>
                                <th className="px-4 py-2 text-left">Data</th>
                                <th className="px-4 py-2 text-left">Número anterior</th>
                                <th className="px-4 py-2 text-left">Novo número</th>
                                <th className="px-4 py-2 text-left">Alterado por</th>
                                <th className="px-4 py-2 text-left">Motivo</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-neutral-50">
                            {numberHistory.map((row, i) => (
                                <tr key={i} className="hover:bg-neutral-50">
                                    <td className="px-4 py-2 text-neutral-800 whitespace-nowrap">{fmtDateTime(row.created_at)}</td>
                                    <td className="px-4 py-2 font-mono text-neutral-900">{row.old_number}</td>
                                    <td className="px-4 py-2 font-mono text-neutral-900">{row.new_number}</td>
                                    <td className="px-4 py-2 text-neutral-800">{row.changed_by || "—"}</td>
                                    <td className="px-4 py-2 text-neutral-700">{row.reason || "—"}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
