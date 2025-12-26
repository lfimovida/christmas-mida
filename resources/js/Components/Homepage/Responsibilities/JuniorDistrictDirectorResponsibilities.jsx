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
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import CreditCard from "../ResponsibilityCards/Credit";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";

export default function JuniorDistrictDirectorResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            <DashboardCard invertColors />
            <NationalRankingCard invertColors />
            <EmitProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <CandidatesCard invertColors />
            <RecruitmentCard invertColors />
            <OrganizationalChartCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <CreditCard invertColors />
            <MyPostTrainingFollowupCard invertColors />
        </ResponsibilityContainer>
    );
}
