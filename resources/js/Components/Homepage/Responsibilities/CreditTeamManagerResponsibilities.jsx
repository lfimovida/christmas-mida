import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import CreditCard from "../ResponsibilityCards/Credit";
import EquipaCard from "../ResponsibilityCards/Equipa";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";

// Gestor(a) de Crédito (team-scoped). Always credit-focused; the insurance cards
// (Simular / Ver Simulações / Rever / Emitir) self-hide when the Gestora is flagged
// credit-only (can_access_insurance === false) and only appear for a Gestora who
// also carries personal insurance production. Data scoping to her own team is
// enforced server-side.
export default function CreditTeamManagerResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <ProcessManagementCard invertColors />
            <BancosMutuantesCard invertColors />
            <SimulateCard invertColors />
            <SimulationsCard invertColors />
            <ReviewProposalsCard invertColors />
            <EmitProposalsCard invertColors />
            <CreditCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <EquipaCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
        </ResponsibilityContainer>
    );
}
