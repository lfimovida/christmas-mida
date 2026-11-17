import { CalendarIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

// LF-100369 G7 — a página do Calendário só diz «estará disponível em breve»;
// o cartão sai de todas as páginas iniciais até ela existir.
const CALENDAR_READY = false;

export default function CalendarCard({ ...props }) {
    if (!CALENDAR_READY) return null;

    // Hidden only when the server says the route refuses (the Coordenador
    // Nacional — NationalCoordinatorBlockedRoutes); open to everyone else.
    if (usePage().props?.routeAccess?.calendar === false) {
        return null;
    }

    return (
        <ResponsibilityCard Icon={CalendarIcon} title="Calendário"             onClick={route("calendar")}
        {...props} />
    );
}
