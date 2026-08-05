import { router } from "@inertiajs/react";
import { IoClose } from "react-icons/io5";

const MONTH_LABELS = [
    "jan", "fev", "mar", "abr", "mai", "jun",
    "jul", "ago", "set", "out", "nov", "dez",
];

const shortDate = (iso) => {
    const [y, m, d] = String(iso).split("-");
    return `${d} ${MONTH_LABELS[Number(m) - 1]} ${y}`;
};

/**
 * Shows the narrowing a link arrived with, and lets it be undone.
 *
 * Arriving here from a dashboard counter filters the list to one consultant and
 * one period. Without this the page looks like the full picture while quietly
 * hiding most of it — the same trap the dashboard's own "Filtrado" badge exists
 * to avoid. Each chip clears its own parameter and reloads.
 */
export default function ActiveListFilters({ filters = {} }) {
    const { consultant, start_date: startDate, end_date: endDate } = filters;

    const chips = [];

    if (consultant?.name) {
        chips.push({ key: "consultant_id", label: consultant.name });
    }

    if (startDate || endDate) {
        const period = startDate && endDate
            ? `${shortDate(startDate)} – ${shortDate(endDate)}`
            : shortDate(startDate || endDate);
        // Both ends belong to one choice, so one ✕ clears the pair.
        chips.push({ key: ["start_date", "end_date"], label: period });
    }

    if (chips.length === 0) return null;

    const clear = (key) => {
        const params = new URLSearchParams(window.location.search);
        (Array.isArray(key) ? key : [key]).forEach((k) => params.delete(k));

        router.get(`${window.location.pathname}?${params.toString()}`, {}, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <div className="flex flex-wrap items-center gap-2">
            <span className="text-xs text-gray-500">A mostrar apenas</span>

            {chips.map((chip) => (
                <button
                    key={String(chip.key)}
                    type="button"
                    onClick={() => clear(chip.key)}
                    title="Remover este filtro"
                    className="inline-flex items-center gap-1 rounded-full bg-accent text-primary text-[11px] font-bold px-3 py-1 hover:bg-accent-hover transition-colors whitespace-nowrap"
                >
                    {chip.label}
                    <IoClose className="size-3" aria-hidden="true" />
                    <span className="sr-only">Remover o filtro {chip.label}</span>
                </button>
            ))}
        </div>
    );
}
