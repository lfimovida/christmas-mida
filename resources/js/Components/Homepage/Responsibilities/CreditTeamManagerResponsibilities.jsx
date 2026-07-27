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
import EmitFundingCard from "../ResponsibilityCards/EmitFunding";
import CreditCard from "../ResponsibilityCards/Credit";
import EquipaCard from "../ResponsibilityCards/Equipa";

// Gestor(a) de Crédito (team-scoped). Always credit-focused; the insurance cards
// (Simular / Ver Simulações / Rever / Emitir) self-hide when the Gestora is flagged
// credit-only (can_access_insurance === false) and only appear for a Gestora who
// also carries personal insurance production. "Emitir Financiamento" is always
// shown — it skips the sector chooser and is the credit counterpart of the
// insurance shortcut. Data scoping to her own team is enforced server-side.
export default function CreditTeamManagerResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <ProcessManagementCard invertColors />
            <SimulateCard invertColors />
            <SimulationsCard invertColors />
            <ReviewProposalsCard invertColors />
            <EmitProposalsCard invertColors />
            <EmitFundingCard invertColors />
            <CreditCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <EquipaCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
        </ResponsibilityContainer>
    );
}
