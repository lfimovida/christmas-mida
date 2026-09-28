import { CommissionsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function CommissionsCard({ ...props }) {
    const target = props.specificRoute ? props.specificRoute : "commissions.financial";
    // LF-100338 — «Comissões» (financeira) só a quem ComissoesController deixa
    // entrar (o SuperAdmin levava 403).
    const canOpenFinancial = useRouteAccess("commissionsFinancial");
    if (target === "commissions.financial" && !canOpenFinancial) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={CommissionsIcon}
            title={props.title ? props.title : "Comissões"}
            onClick={route(target)}
            {...props}
        />
    );
}
