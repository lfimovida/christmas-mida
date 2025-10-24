import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import CandidatesCard from "../ResponsibilityCards/Candidates";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";

export default function JuniorDistrictDirectorResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard invertColors />
                <NationalRankingCard invertColors />
                <EmitProposalsCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <CandidatesCard invertColors />
                <RecruitmentCard invertColors />
                <OrganizationalChartCard invertColors />
                <PerformanceEvaluationCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
