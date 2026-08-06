import { router } from "@inertiajs/react";
import { IoClose } from "react-icons/io5";

/**
 * Shows the narrowing a link arrived with, and lets it be undone.
 *
 * Arriving here from a dashboard counter filters the list to one consultant, or
 * to a team. Without this the page looks like the full picture while quietly
 * hiding most of it — the same trap the dashboard's own "Filtrado" badge exists
 * to avoid. Each chip clears its own parameters and reloads.
 *
 * No period chip: this page has no date filter, because it groups the cards by
 * the deed date and the dashboard counts by the submission date.
 */
export default function ActiveListFilters({ filters = {} }) {
    const { consultant, team } = filters;

    const chips = [];

    if (consultant?.name) {
        chips.push({ key: "consultant_id", label: consultant.name });
    }

    // A narrowing to several people is named by what they are ("3 diretores de
    // equipa"), with the names themselves on hover.
    //
    // Both keys go: team_roots only words this chip ("3 diretores de equipa"
    // rather than "10 pessoas"), so on its own it filters nothing and just rides
    // along on every later navigation of this page, which rebuilds the query
    // string from the current URL.
    if (team?.label) {
        chips.push({
            key: ["consultant_ids", "team_roots"],
            label: team.label,
            title: team.names?.join(", "),
        });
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
