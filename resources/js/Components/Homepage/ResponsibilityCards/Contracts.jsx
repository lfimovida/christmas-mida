import { usePage } from "@inertiajs/react";
import { ContractsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ContractsCard({ ...props }) {
    // LF-100124 — /painel/contratos is role-gated; don't offer it to a user the
    // server has listed as denied (see DashboardCard).
    const deniedPanels = usePage().props.deniedDashboardPanels ?? [];

    if (!props.onClick && deniedPanels.includes("dashboard.contracts")) {
        return null;
    }

    return (
        <ResponsibilityCard 
            Icon={ContractsIcon} 
            title="Contratos" 
            onClick={props.onClick || route("dashboard.contracts")}
            {...props} 
        />
    );
}
