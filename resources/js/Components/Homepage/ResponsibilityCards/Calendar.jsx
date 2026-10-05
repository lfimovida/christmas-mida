import { CalendarIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function CalendarCard({ ...props }) {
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
