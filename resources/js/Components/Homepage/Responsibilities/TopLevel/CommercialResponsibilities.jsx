import ResponsibilityContainer from "../../ResponsibilityContainer";
import SimulateCard from "../../ResponsibilityCards/Simulate";
import OrganizationalChartCard from "../../ResponsibilityCards/OrganizationalChart";
import EmitProposalsCard from "../../ResponsibilityCards/EmitProposals";
import RecruitmentCard from "../../ResponsibilityCards/Recruitment";

import EvaluationAnalysisCard from "../../ResponsibilityCards/EvaluationAnalysis";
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

    // Determine the specific route based on user role
    const getSpecificRoute = () => {
        if (userRole === 'CEO') {
            return 'performance.analysis-operations-director';
        } else if (userRole === 'OperationsDirector') {
            return 'performance.analysis-coordinators';
        }
        return 'performance.analysis-coordinators'; // Default fallback
    };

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
                <EvaluationAnalysisCard specificRoute={getSpecificRoute()} />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                <StaffRegistrationsCard />
                <CandidatesCard />
                <NationalRankingCard />
            </ResponsibilityContainer>
        </>
    );
}
