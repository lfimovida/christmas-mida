import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100326 — as leads dos agentes imobiliários (o Gestor(a) de Imobiliário vê
// as de todos, só em leitura; RealEstateAgentController::VIEWER_ROLES).
export default function RealEstateAgentLeadsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            title="Leads Imobiliário"
            onClick={route("real-estate-agent.leads")}
            {...props}
        />
    );
}
