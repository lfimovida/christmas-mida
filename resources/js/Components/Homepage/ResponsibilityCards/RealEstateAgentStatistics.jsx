import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100326 — estatísticas das casas e leads dos agentes (o Gestor(a) de
// Imobiliário vê os números de todos; RealEstateAgentController::VIEWER_ROLES).
export default function RealEstateAgentStatisticsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title="Estatísticas dos Agentes"
            onClick={route("real-estate-agent.statistics")}
            {...props}
        />
    );
}
