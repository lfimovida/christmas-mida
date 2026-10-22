import { useState } from "react";
import { IoChevronDown, IoChevronUp } from "react-icons/io5";

const SOURCE_LABELS = {
    "carteira_import": "Importação Carteira",
    "rvs_import": "Importação RVS",
    "company_sheet_import": "Importação Folha da Empresa",
    "manual-edit": "Edição Manual",
    "original": "Original",
    // legado / retrocompatibilidade
    "import": "Importação RVS",
    "manual": "Manual",
    "api": "API",
};

// Fallback legível para fontes não mapeadas: substitui _ e - por espaços e
// capitaliza cada palavra (nunca mostra a chave técnica em cru).
function sourceLabel(source) {
    if (!source) return "—";
    if (SOURCE_LABELS[source]) return SOURCE_LABELS[source];
    return String(source)
        .replace(/[_-]+/g, " ")
        .replace(/\b\w/g, (c) => c.toUpperCase());
}

function fmt(value) {
    if (value === null || value === undefined) return "—";
    return `€ ${parseFloat(value).toFixed(2)}`;
}

function fmtDate(dateStr) {
    if (!dateStr) return "—";
    try {
        return new Date(dateStr).toLocaleDateString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
        });
    } catch {
        return dateStr;
    }
}

export default function PolicyPriceHistory({ priceHistory }) {
    const [open, setOpen] = useState(false);

    if (!priceHistory || priceHistory.length === 0) return null;

    return (
        <div className="mt-4 border border-neutral-100 rounded-2xl overflow-hidden">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="w-full flex items-center justify-between px-4 py-3 bg-neutral-50 hover:bg-neutral-100 transition-colors text-left"
            >
                <span className="text-sm font-semibold text-neutral-800">
                    Histórico de Preços ({priceHistory.length} {priceHistory.length === 1 ? "entrada" : "entradas"})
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
                                <th className="px-4 py-2 text-left">Data Efetiva</th>
                                <th className="px-4 py-2 text-right">API Base</th>
                                <th className="px-4 py-2 text-right">API Complementar</th>
                                <th className="px-4 py-2 text-right">Total</th>
                                <th className="px-4 py-2 text-left">Fonte</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-neutral-50">
                            {priceHistory.map((entry, i) => {
                                const base = parseFloat(entry.base_api || 0);
                                const comp = parseFloat(entry.complementary_api || 0);
                                return (
                                    <tr key={i} className="hover:bg-neutral-50">
                                        <td className="px-4 py-2 text-neutral-800">{fmtDate(entry.effective_date)}</td>
                                        <td className="px-4 py-2 text-right font-mono">{fmt(base)}</td>
                                        <td className="px-4 py-2 text-right font-mono">{fmt(comp)}</td>
                                        <td className="px-4 py-2 text-right font-mono font-semibold">{fmt(base + comp)}</td>
                                        <td className="px-4 py-2 text-neutral-600 text-xs">
                                            {sourceLabel(entry.source)}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
