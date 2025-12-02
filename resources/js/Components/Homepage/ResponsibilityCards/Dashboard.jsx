import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DashboardCard({ ...props }) {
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
