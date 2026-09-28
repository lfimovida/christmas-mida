import { router } from "@inertiajs/react";
import { IoClose } from "react-icons/io5";
import { CREDIT_SCOPE_KEYS } from "@/lib/creditListScope";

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
/**
 * As chaves que o ✕ do chip de equipa tem de apagar: todas as que estreitam,
 * menos a do chip do consultor, que tem o seu próprio ✕.
 *
 * Derivada da lista do `creditListScope`, e não escrita aqui, porque foi
 * precisamente por serem duas listas que o ✕ ficou inerte no caminho do
 * marcador: a lista das chaves que estreitam cresceu e a das que se limpam não
 * (LF-1374). Uma chave nova entra nas duas de uma vez.
 */
export const TEAM_KEYS = CREDIT_SCOPE_KEYS.filter((key) => key !== "consultant_id");

export default function ActiveListFilters({ filters = {} }) {
    const { consultant, team } = filters;

    const chips = [];

    if (consultant?.name) {
        chips.push({ key: "consultant_id", label: consultant.name });
    }

    // A narrowing to several people is named by what they are ("3 diretores de
    // equipa"), with the names themselves on hover.
    //
    // ALL FOUR keys go, and that is the point of the list rather than a single
    // key. team_roots only words this chip ("3 diretores de equipa" rather than
    // "10 pessoas"), so on its own it filters nothing and just rides along on
    // every later navigation of this page, which rebuilds the query string from
    // the current URL. And the same set of people can arrive EITHER enumerated
    // (consultant_ids) OR as the marker the server resolves
    // (scope=network&network_role=…): clearing only the enumerated form left
    // the marker in the URL, so the ✕ rebuilt the same page — same chip, same
    // total, nothing undone. That is precisely the trap this file's sibling
    // comment describes for the consultant chip: an ✕ that changes nothing
    // tells the reader there is more behind it than there is (LF-1374).
    if (team?.label) {
        chips.push({
            key: TEAM_KEYS,
            label: team.label,
            title: team.names?.length ? team.names.join(", ") : undefined,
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
            <span className="text-xs text-neutral-600">A mostrar apenas</span>

            {chips.map((chip) => (
                <button
                    key={String(chip.key)}
                    type="button"
                    onClick={() => clear(chip.key)}
                    title={chip.title ? `${chip.title} — clique para remover` : "Remover este filtro"}
                    className="inline-flex items-center gap-1 rounded-full bg-accent text-primary text-xs font-bold px-3 py-1 hover:bg-accent-hover transition-colors whitespace-nowrap"
                >
                    {chip.label}
                    <IoClose className="size-3" aria-hidden="true" />
                    <span className="sr-only">Remover o filtro {chip.label}</span>
                </button>
            ))}

            {/* Naming directors invites the reader to assume their teams came
                along. They did not. */}
            {team?.note && <span className="text-xs text-neutral-600">{team.note}</span>}
        </div>
    );
}
