import { IoClose } from "react-icons/io5";
import { Button } from "@/Components/ui/button";

const MONTH_LABELS = [
    "jan", "fev", "mar", "abr", "mai", "jun",
    "jul", "ago", "set", "out", "nov", "dez",
];

const shortDate = (iso) => {
    const [y, m, d] = String(iso).split("-");
    return `${d} ${MONTH_LABELS[Number(m) - 1]} ${y}`;
};

/**
 * Every block defaults to the current month. This badge appears only when the
 * user has picked a DIFFERENT period, so the numbers are never mistaken for the
 * default view. Clicking it goes back to the current month.
 *
 * Shared by the Pessoal and Equipa tabs — both default the same way, so both
 * need the same warning.
 */
export default function FilterBadge({ startDate, endDate, onClear }) {
    if (!startDate && !endDate) return null;

    const period = startDate && endDate
        ? `${shortDate(startDate)} – ${shortDate(endDate)}`
        : shortDate(startDate || endDate);

    return (
        <Button variant="primary" size="sm" className="whitespace-nowrap gap-1"
            type="button"
            onClick={onClear}
            title={`A mostrar ${period}. Clica para voltar ao mês atual.`}
        >
            Filtrado
            <IoClose className="size-3" aria-hidden="true" />
            <span className="sr-only">Voltar ao mês atual</span>
        </Button>
    );
}
