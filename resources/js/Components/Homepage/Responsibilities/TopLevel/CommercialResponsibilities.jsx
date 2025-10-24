import ResponsibilityContainer from "../../ResponsibilityContainer";
import SimulateCard from "../../ResponsibilityCards/Simulate";
import OrganizationalChartCard from "../../ResponsibilityCards/OrganizationalChart";
import EmitProposalsCard from "../../ResponsibilityCards/EmitProposals";
import RecruitmentCard from "../../ResponsibilityCards/Recruitment";
import PerformanceEvaluationCard from "../../ResponsibilityCards/PerformanceEvaluation";
import StaffRegistrationsCard from "../../ResponsibilityCards/StaffRegistrations";
import CandidatesCard from "../../ResponsibilityCards/Candidates";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import DashboardCard from "../../ResponsibilityCards/Dashboard";

export default function CommercialResponsibilities({ isOpen, userRole }) {
    const getCommercialDashboardTitle = () => (
        <>
            Dashboard<br></br>Comercial
        </>
    );

    return (
        <>
            <ResponsibilityContainer isOpen={isOpen}>
                <SimulateCard />
                <OrganizationalChartCard />
                <EmitProposalsCard />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                <RecruitmentCard />
                <DashboardCard title={getCommercialDashboardTitle()} />
                <PerformanceEvaluationCard />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                <StaffRegistrationsCard />
                <CandidatesCard />
                <NationalRankingCard />
            </ResponsibilityContainer>
        </>
    );
}
