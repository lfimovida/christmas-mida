import { Link } from "@inertiajs/react";
import { FaVideo } from "react-icons/fa";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function MidaMeetingsCard() {
    const meetings = useRouteAccess("midaMeetings");
    const finance = useRouteAccess("midaMeetingFinance");
    if (!meetings && !finance) return null;

    return (
        <section aria-label="MIDA Meetings" className="w-full rounded-xl bg-accent p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center gap-5 text-primary">
            <FaVideo aria-hidden="true" className="w-12 h-12 shrink-0" />
            <div className="flex-1">
                <h3 className="text-2xl sm:text-3xl font-black">MIDA Meetings</h3>
                <div className="flex flex-wrap gap-3 mt-4">
                    {meetings && <Link href={route("mida-meetings.index")} className="rounded-full bg-primary px-6 py-3 text-sm font-bold text-white hover:bg-primary-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">Reuniões</Link>}
                    {finance && <Link href={route("mida-meetings.finance")} className="rounded-full bg-primary px-6 py-3 text-sm font-bold text-white hover:bg-primary-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">Financeiro</Link>}
                </div>
            </div>
        </section>
    );
}
