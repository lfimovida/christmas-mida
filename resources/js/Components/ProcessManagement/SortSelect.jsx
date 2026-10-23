// Shared sort control for the credit-process card lists (Stage, Priority,
// Issuer, Completed). Lets the user order processes by creation date or
// client name, ascending or descending, on top of the existing search bar.

export const SORT_OPTIONS = [
    { value: "", label: "Ordenar por..." },
    { value: "date_desc", label: "Data (mais recente)" },
    { value: "date_asc", label: "Data (mais antiga)" },
    { value: "name_asc", label: "Nome (A-Z)" },
    { value: "name_desc", label: "Nome (Z-A)" },
];

// Returns a new sorted array; the original list (backend order) is kept
// intact so clearing the sort restores it.
export function sortConsultants(consultants, sortBy) {
    if (!sortBy) {
        return consultants;
    }

    const sorted = [...consultants];

    if (sortBy === "date_asc" || sortBy === "date_desc") {
        const dir = sortBy === "date_asc" ? 1 : -1;
        // createdAt is "YYYY-MM-DD HH:mm:ss", so plain string comparison
        // sorts chronologically. Entries without a date go last.
        sorted.sort((a, b) => {
            if (!a.createdAt && !b.createdAt) return 0;
            if (!a.createdAt) return 1;
            if (!b.createdAt) return -1;
            return dir * a.createdAt.localeCompare(b.createdAt);
        });
    } else if (sortBy === "name_asc" || sortBy === "name_desc") {
        const dir = sortBy === "name_asc" ? 1 : -1;
        sorted.sort((a, b) =>
            dir * (a.clientName || "").localeCompare(b.clientName || "", "pt", { sensitivity: "base" })
        );
    }

    return sorted;
}

export default function SortSelect({ value, onChange, className = "" }) {
    return (
        <select
            value={value}
            onChange={(e) => onChange(e.target.value)}
            aria-label="Ordenar processos"
            className={`rounded-full bg-white border-none px-4 py-4 text-sm leading-6 cursor-pointer focus:outline-none focus:ring-2 focus:ring-primary/20 ${
                value ? "text-neutral-900" : "text-neutral-600"
            } ${className}`}
        >
            {SORT_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}
