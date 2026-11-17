import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100250 — the Lead Centre (CRM board) is daily work, not a report, so it gets
// its own homepage entry instead of living only behind the dashboard Leads tab.
// Data is scoped server-side (LeadController::scopeIds), so the card needs no gate.
export default function LeadCenterCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            tourId="card-lead-centre"
            title="Centro de Leads"
            onClick={route("leads.index")}
            {...props}
        />
    );
}
