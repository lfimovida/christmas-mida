import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationHistoryCard from "../ResponsibilityCards/SimulationHistory";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import LeadsCard from "../ResponsibilityCards/Leads";

// LF-100326 — Coordenador(a) Norte / Sul: os cartões do Coordenador
// (CoordinatorResponsibilities). Decisão do André (24/09): os regionais entram
// em /processos e na Academia como o Coordenador — as guardas dessas rotas
// passaram a incluí-los, e os cartões voltaram. «Registos Internos» e «Rever
// Propostas» decidem-se sozinhos pela regra da rota (canRegisterStaff e
// routeAccess.reviewProposals): hoje ambos false para eles, como para o
// Coordenador. A lista de rotas desenhadas está em
// tests/fixtures/homepage_role_cards.json.
export default function RegionalCoordinatorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            <DashboardCard invertColors />
            <NationalRankingCard invertColors />
            {/* LF-1931 — abre /painel/leads (LF-1796: o painel da coordenação desenha-as). */}
            <LeadsCard invertColors />
            <SimulateCard invertColors />
            <SimulationHistoryCard invertColors />
            {/* LF-1403 — um só «Rever» (seguros + crédito); a quem só entra em
                /processos continua a mostrar «Processos de Crédito». */}
            <ReviewProposalsCard invertColors withCredit />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <RecruitmentCard user={user} invertColors />
            <OrganizationalChartCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <StaffRegistrationsCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
            <PostTrainingFollowupCard invertColors />
        </ResponsibilityContainer>
    );
}
