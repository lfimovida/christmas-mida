import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// LF-1931 — o cartão segue `routeAccess.dashboardLeads` (a mesma regra da rota
// /painel/leads), para nunca levar a quem a rota recusa (o Coordenador Nacional).
export default function LeadsCard({ ...props }) {
    const allowed = useRouteAccess("dashboardLeads");

    if (!allowed) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            title="Leads"
            onClick={props.onClick || route("dashboard.leads")}
            {...props}
        />
    );
}
