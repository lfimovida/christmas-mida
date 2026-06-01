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
        <div className="mt-4 border border-gray-200 rounded-xl overflow-hidden">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="w-full flex items-center justify-between px-4 py-3 bg-gray-50 hover:bg-gray-100 transition-colors text-left"
            >
                <span className="text-sm font-semibold text-gray-700">
                    Histórico de alterações ao número ({numberHistory.length} {numberHistory.length === 1 ? "alteração" : "alterações"})
                </span>
                {open ? (
                    <IoChevronUp className="text-gray-500 shrink-0" />
                ) : (
                    <IoChevronDown className="text-gray-500 shrink-0" />
                )}
            </button>

            {open && (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="text-xs text-gray-500 uppercase bg-gray-50 border-b border-gray-200">
                            <tr>
                                <th className="px-4 py-2 text-left">Data</th>
                                <th className="px-4 py-2 text-left">Número anterior</th>
                                <th className="px-4 py-2 text-left">Novo número</th>
                                <th className="px-4 py-2 text-left">Alterado por</th>
                                <th className="px-4 py-2 text-left">Motivo</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {numberHistory.map((row, i) => (
                                <tr key={i} className="hover:bg-gray-50">
                                    <td className="px-4 py-2 text-gray-700 whitespace-nowrap">{fmtDateTime(row.created_at)}</td>
                                    <td className="px-4 py-2 font-mono text-gray-800">{row.old_number}</td>
                                    <td className="px-4 py-2 font-mono text-gray-800">{row.new_number}</td>
                                    <td className="px-4 py-2 text-gray-700">{row.changed_by || "—"}</td>
                                    <td className="px-4 py-2 text-gray-600">{row.reason || "—"}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
