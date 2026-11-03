import { usePage } from "@inertiajs/react";
import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// `accessKey` (LF-100338): a entrada de `routeAccess` da rota deste cartão.
// O DashboardCard serve várias rotas, por isso quem o usa diz qual é a guarda;
// com `accessKey` e a entrada a false, o cartão não se desenha.
export default function DashboardCard({ accessKey, ...props }) {
    const allowed = useRouteAccess(accessKey);
    // LF-100124 — the server lists the gated /painel/* panels this user cannot
    // open (DashboardAccess::ROUTE_ROLES). A card pointing at one of them would
    // only lead to "Acesso Negado", so it is not drawn. Cards without a
    // specificRoute go to /painel, which is open to everyone.
    // Os dois hooks correm antes de qualquer return (regra dos hooks).
    const deniedPanels = usePage().props.deniedDashboardPanels ?? [];

    if (accessKey && !allowed) {
        return null;
    }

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
            tourId="card-dashboard"
            title={props.title ? props.title : "Dashboard"}
            onClick={getRoute()}
            {...props}
        />
    );
}
