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
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function CommercialResponsibilities({ isOpen, user }) {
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
                <EvaluationAnalysisCard />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen={isOpen}>
                {hasStaffManagementAccess(user) && <StaffRegistrationsCard />}
                <CandidatesCard />
                <NationalRankingCard />
            </ResponsibilityContainer>
        </>
    );
}
