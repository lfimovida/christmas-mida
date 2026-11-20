import NavLink from "@/Components/NavLink";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function MeetingNavigation({ active }) {
    const meetings = useRouteAccess("midaMeetings");
    const finance = useRouteAccess("midaMeetingFinance");
    if (!meetings && !finance) return null;

    return (
        <nav aria-label="Reuniões MIDA" className="flex gap-6 border-b border-neutral-200 mb-6">
            {[
                [meetings, "meetings", "mida-meetings.index", "Reuniões"],
                [finance, "finance", "mida-meetings.finance", "Custos"],
            ].filter(([allowed]) => allowed).map(([, key, destination, label]) => (
                <NavLink key={key} href={route(destination)} active={active === key}
                    aria-current={active === key ? "page" : undefined}
                    className={`pb-3 ${active === key ? "!border-accent" : ""}`}>
                    {label}
                </NavLink>
            ))}
        </nav>
    );
}
