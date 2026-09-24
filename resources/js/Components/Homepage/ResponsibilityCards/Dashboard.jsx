import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// `accessKey` (LF-100338): a entrada de `routeAccess` da rota deste cartão.
// O DashboardCard serve várias rotas, por isso quem o usa diz qual é a guarda;
// com `accessKey` e a entrada a false, o cartão não se desenha.
export default function DashboardCard({ accessKey, ...props }) {
    const allowed = useRouteAccess(accessKey);
    if (accessKey && !allowed) {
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
