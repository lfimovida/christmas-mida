import { usePage } from "@inertiajs/react";
import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DashboardCard({ ...props }) {
    // LF-100124 — the server lists the gated /painel/* panels this user cannot
    // open (DashboardAccess::ROUTE_ROLES). A card pointing at one of them would
    // only lead to "Acesso Negado", so it is not drawn. Cards without a
    // specificRoute go to /painel, which is open to everyone.
    const deniedPanels = usePage().props.deniedDashboardPanels ?? [];

    if (props.specificRoute && deniedPanels.includes(props.specificRoute)) {
        return null;
    }

    const getRoute = () => {
        if (props.specificRoute) {
            return route(props.specificRoute);
        }
        // Check if user is CreditManager and route to credit dashboard
        const userRole = window.Laravel?.user?.roles?.[0]?.name;
        if (userRole === 'CreditManager' || userRole === 'Gestão de Crédito') {
            return route("dashboard.credit");
        }
        return route("dashboard");
    };

    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title={props.title ? props.title : "Dashboard"}
            onClick={getRoute()}
            {...props}
        />
    );
}
