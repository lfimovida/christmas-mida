import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import SimulateCard from "../ResponsibilityCards/Simulate";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";

// LF-100326 — Coordenador(a) Norte / Sul. Os cartões do Coordenador
// (CoordinatorResponsibilities) MENOS os que abrem rotas que hoje recusam os
// coordenadores regionais: Gestão de Processos (/processos → 404,
// ProcessManagementController::checkAccess), Candidatos/Recrutamento (academia:
// role:…|Coordinator, sem os regionais) e Registos Internos (/equipa). Não se
// alargou nenhuma guarda. «Rever Propostas» decide-se sozinho
// (routeAccess.reviewProposals: hoje false para eles).
// A lista de rotas desenhadas está em tests/fixtures/homepage_role_cards.json.
export default function RegionalCoordinatorResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            <DashboardCard invertColors />
            <NationalRankingCard invertColors />
            <SimulateCard invertColors />
            <ReviewProposalsCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <OrganizationalChartCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <PostTrainingFollowupCard invertColors />
        </ResponsibilityContainer>
    );
}
