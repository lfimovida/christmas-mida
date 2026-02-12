import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import ProductionCard from "../ResponsibilityCards/Production";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import CreditCard from "../ResponsibilityCards/Credit";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";

export default function TeamDirectorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <SimulateCard invertColors />
            <EmitProposalsCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {<ProductionCard invertColors />}
            {<RecruitmentCard invertColors />}
            {<OrganizationalChartCard invertColors />}
            <PerformanceEvaluationCard invertColors />
            {<NationalRankingCard invertColors />}
            <CreditCard invertColors />
            <MyPostTrainingFollowupCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
