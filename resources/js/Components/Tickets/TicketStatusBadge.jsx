import { ticketStatusClass } from "@/lib/tickets";

export default function TicketStatusBadge({ status, label }) {
    return (
        <span className={`inline-flex px-2 py-1 text-xs font-semibold rounded-full whitespace-nowrap ${ticketStatusClass(status)}`}>
            {label}
        </span>
    );
}
