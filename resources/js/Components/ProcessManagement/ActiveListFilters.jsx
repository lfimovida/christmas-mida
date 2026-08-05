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
    const { consultant, team, start_date: startDate, end_date: endDate } = filters;

    const chips = [];

    if (consultant?.name) {
        chips.push({ key: "consultant_id", label: consultant.name });
    }

    // A narrowing to several people is named by what they are ("3 diretores de
    // equipa"), with the names themselves on hover.
    if (team?.label) {
        chips.push({ key: "consultant_ids", label: team.label, title: team.names?.join(", ") });
    }

    if (startDate || endDate) {
        // The "Desde sempre" scope travels as a deliberately wide range (the credit
        // lists have no date default of their own). Spelling out "01 jan 2000 –
        // 31 dez 2100" would read as a bug, so it gets its name back.
        const unbounded = String(startDate).startsWith("2000-01-01")
            && String(endDate).startsWith("2100-12-31");

        const period = unbounded
            ? "Desde sempre"
            : startDate && endDate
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
                    title={chip.title ? `${chip.title} — clique para remover` : "Remover este filtro"}
                    className="inline-flex items-center gap-1 rounded-full bg-accent text-primary text-[11px] font-bold px-3 py-1 hover:bg-accent-hover transition-colors whitespace-nowrap"
                >
                    {chip.label}
                    <IoClose className="size-3" aria-hidden="true" />
                    <span className="sr-only">Remover o filtro {chip.label}</span>
                </button>
            ))}

            {/* Naming directors invites the reader to assume their teams came
                along. They did not. */}
            {team?.note && <span className="text-xs text-gray-500">{team.note}</span>}
        </div>
    );
}
