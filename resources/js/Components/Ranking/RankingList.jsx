import { useState, useMemo } from "react";
import UserAvatar from "@/Components/UserAvatar";

// The expandable per-director drill-down that used to live here was removed:
// buildRanking() never wrote the `team` key it depended on, so `expandable` was
// always false and ~90 lines of it were unreachable.

const PER_PAGE = 10;

const formatValue = (value, unit) => {
    const n = Number(value || 0).toLocaleString("de-DE", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    return unit === "€" ? `${n} €` : `${n} ${unit}`;
};

// Medal accent for the top three positions; plain for the rest.
const RANK_STYLE = {
    1: { ring: "ring-2 ring-amber-400", badge: "bg-amber-400 text-white", glow: "bg-amber-50" },
    2: { ring: "ring-2 ring-neutral-200", badge: "bg-neutral-200 text-neutral-900", glow: "bg-neutral-50" },
    3: { ring: "ring-2 ring-orange-300", badge: "bg-orange-300 text-white", glow: "bg-orange-50" },
};
const DEFAULT_RANK_STYLE = { ring: "", badge: "bg-primary text-white", glow: "bg-white" };

export default function RankingList({ items = [], unit = "€", hideValues = false, viewerId = null }) {
    const [query, setQuery] = useState("");
    const [page, setPage] = useState(1);

    const filtered = useMemo(() => {
        if (!query.trim()) return items;
        const q = query.toLowerCase();
        return items.filter(
            (item) =>
                item.name?.toLowerCase().includes(q) ||
                item.email?.toLowerCase().includes(q)
        );
    }, [items, query]);

    const totalPages = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
    const safePage = Math.min(page, totalPages);
    const pageItems = filtered.slice((safePage - 1) * PER_PAGE, safePage * PER_PAGE);

    const handleQuery = (e) => {
        setQuery(e.target.value);
        setPage(1);
    };

    // Build the page-number + ellipsis display list with stable keys.
    const displayPages = useMemo(() => {
        const visible = Array.from({ length: totalPages }, (_, i) => i + 1).filter(
            (p) => p === 1 || p === totalPages || Math.abs(p - safePage) <= 1
        );
        const pages = [];
        let prev = 0;
        for (const p of visible) {
            if (p - prev > 1) pages.push({ type: "ellipsis", key: `ellipsis-${prev + 1}` });
            pages.push({ type: "page", key: `page-${p}`, value: p });
            prev = p;
        }
        return pages;
    }, [totalPages, safePage]);

    if (!items.length) {
        return (
            <div className="flex flex-col items-center justify-center py-16 text-center text-neutral-600">
                <div className="text-4xl mb-2">🏆</div>
                <p className="text-sm">Sem produção registada neste período.</p>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-3">
            {/* FIX m4: show search only when items exceed one full page */}
            {items.length > PER_PAGE && (
                <input
                    type="text"
                    value={query}
                    onChange={handleQuery}
                    placeholder="Pesquisar por nome ou email…"
                    aria-label="Pesquisar consultor por nome ou email"
                    className="w-full sm:w-72 rounded-lg border border-neutral-200 text-sm px-3 py-1.5 focus:outline-none focus:ring-2 focus:ring-accent"
                />
            )}

            {filtered.length === 0 ? (
                <div className="flex flex-col items-center justify-center py-12 text-center text-neutral-600">
                    <p className="text-sm">Nenhum resultado para &ldquo;{query}&rdquo;.</p>
                </div>
            ) : (
                <>
                    <div className="flex flex-col gap-2 sm:gap-3">
                        {pageItems.map((item) => {
                            const style = RANK_STYLE[item.rank] || DEFAULT_RANK_STYLE;
                            // The viewer's own row, wherever it lands. Marked so
                            // the podium and the "where am I" line below it read
                            // as the same person, not two coincidences.
                            const isViewer = viewerId != null && item.id === viewerId;
                            return (
                                <div
                                    key={item.id}
                                    className={`rounded-2xl border ${isViewer ? "border-accent ring-1 ring-accent" : "border-neutral-100"} ${style.glow} ${style.ring}`}
                                >
                                    <div className="flex items-center gap-3 sm:gap-4 p-3 sm:p-4">
                                        <div
                                            className={`flex-shrink-0 flex items-center justify-center w-8 h-8 sm:w-9 sm:h-9 rounded-full text-sm font-bold ${style.badge}`}
                                        >
                                            {item.rank}
                                        </div>
                                        <div className="flex-shrink-0">
                                            <UserAvatar
                                                photo={item.avatar}
                                                name={item.name}
                                                size="w-10 h-10 sm:w-12 sm:h-12"
                                            />
                                        </div>
                                        <div className="flex-1 min-w-0 flex flex-col">
                                            <div className="text-primary text-xs sm:text-sm font-bold truncate">
                                                {item.name}
                                                {isViewer && (
                                                    <span className="ml-1 font-normal text-accent-ink">(tu)</span>
                                                )}
                                            </div>
                                            {item.email && (
                                                <div className="text-neutral-600 text-xs truncate">
                                                    {item.email}
                                                </div>
                                            )}
                                        </div>
                                        {!hideValues && (
                                            <div className="flex-shrink-0 text-primary text-xs sm:text-base font-bold whitespace-nowrap">
                                                {formatValue(item.value, unit)}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    {/* Pagination */}
                    {totalPages > 1 && (
                        <div className="flex items-center justify-between border-t border-neutral-100 px-4 py-3 mt-2">
                            <p className="text-sm text-neutral-600">
                                {(safePage - 1) * PER_PAGE + 1}–{Math.min(safePage * PER_PAGE, filtered.length)} de {filtered.length}
                            </p>
                            <div className="flex gap-1">
                                <button
                                    onClick={() => setPage((p) => Math.max(1, p - 1))}
                                    disabled={safePage === 1}
                                    aria-label="Página anterior"
                                    className="px-3 py-1 text-sm border rounded-lg disabled:opacity-40 hover:bg-neutral-50"
                                >
                                    Anterior
                                </button>
                                {displayPages.map((item) =>
                                    item.type === "ellipsis" ? (
                                        <span key={item.key} className="px-2 py-1 text-sm text-neutral-600">...</span>
                                    ) : (
                                        <button
                                            key={item.key}
                                            onClick={() => setPage(item.value)}
                                            aria-label={`Página ${item.value}`}
                                            aria-current={safePage === item.value ? "page" : undefined}
                                            className={`px-3 py-1 text-sm border rounded-lg ${safePage === item.value ? "bg-primary text-white border-primary" : "hover:bg-neutral-50"}`}
                                        >
                                            {item.value}
                                        </button>
                                    )
                                )}
                                <button
                                    onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                                    disabled={safePage === totalPages}
                                    aria-label="Página seguinte"
                                    className="px-3 py-1 text-sm border rounded-lg disabled:opacity-40 hover:bg-neutral-50"
                                >
                                    Seguinte
                                </button>
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
