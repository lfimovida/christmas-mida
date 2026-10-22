import { router } from "@inertiajs/react";

// The four concluded states the process area already uses — same labels and
// same order as the CONCLUÍDOS group in the side menu. No new state is invented
// here: the list must speak the vocabulary the credit team already knows.
export const STATUS_OPTIONS = [
    { value: "escriturados", label: "Escriturados" },
    { value: "descontinuados", label: "Descontinuados" },
    { value: "cancelados", label: "Cancelados" },
    { value: "recusados-rgpd", label: "Recusados RGPD" },
];

/**
 * Switches the list between credit views while keeping whatever narrowing is
 * already applied — arriving filtered to one consultant and changing the phase
 * should not silently widen the list back to everyone.
 */
export default function StatusSelect({ value, className = "" }) {
    const change = (status) => {
        const params = new URLSearchParams(window.location.search);
        router.get(`/processos/concluidos/${status}?${params.toString()}`, {}, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <select
            value={value}
            onChange={(e) => change(e.target.value)}
            aria-label="Fase dos processos"
            className={`rounded-full bg-white border-none px-4 py-4 text-sm leading-6 cursor-pointer text-neutral-900 focus:outline-none focus:ring-2 focus:ring-primary/20 ${className}`}
        >
            {STATUS_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}
