import ResponsibilityContainer from "../../ResponsibilityContainer";
import SimulateCard from "../../ResponsibilityCards/Simulate";
import SimulationsCard from "../../ResponsibilityCards/Simulations";
import LeadCenterCard from "../../ResponsibilityCards/LeadCenter";
import OrganizationalChartCard from "../../ResponsibilityCards/OrganizationalChart";
import EmitProposalsCard from "../../ResponsibilityCards/EmitProposals";
import RecruitmentCard from "../../ResponsibilityCards/Recruitment";
import PerformanceEvaluationCard from "../../ResponsibilityCards/PerformanceEvaluation";
import StaffRegistrationsCard from "../../ResponsibilityCards/StaffRegistrations";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CreditCard from "../../ResponsibilityCards/Credit";

export default function CommercialResponsibilities({ isOpen, user, userRole }) {
    const getCommercialDashboardTitle = () => (
        <>
            Dashboard<br></br>Comercial
        </>
    );

    // Determine the route based on user role
    // CEO and SuperAdmin go to team, OperationsDirector goes to personal
    const getPerformanceRoute = () => {
        if (userRole === 'CEO' || userRole === 'SuperAdmin') {
            return "performance.analysis.team";
        }
        if (userRole === 'OperationsDirector') {
            return "performance.analysis.personal";
        }
        // Default fallback
        return "performance.analysis.personal";
    };

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {/* LF-100338 — /painel/equipa só abre a quem tem o separador Equipa
                (DashboardController::canOpenTeamTab); os outros eram mandados para /painel. */}
            <DashboardCard title={getCommercialDashboardTitle()} specificRoute="dashboard.team" accessKey="dashboardTeam" />
            <SimulateCard />
            <SimulationsCard />
            <LeadCenterCard />
            {<OrganizationalChartCard />}
            <EmitProposalsCard />
            {/* LF-1398: lista de candidatos + adicionar para CEO, Diretor de
                Operações e Coordenadores (Nacional inclusive). */}
            {<RecruitmentCard user={user} />}
            <PerformanceEvaluationCard specificRoute={getPerformanceRoute()} />
            <StaffRegistrationsCard />
            <NationalRankingCard />
            {/* LF-1472 — o extrato pessoal (/comissoes) também para o Coordenador
                (Nacional inclusive) e o Diretor de Operações; só se desenha a quem
                homepageNavigation.personalCommissions deixa. */}
            <CreditCard />
        </ResponsibilityContainer>
    );
}
