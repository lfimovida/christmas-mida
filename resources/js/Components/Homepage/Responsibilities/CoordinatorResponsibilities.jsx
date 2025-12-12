import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CandidatesCard from "../ResponsibilityCards/Candidates";
import EvaluationAnalysisCard from "../ResponsibilityCards/EvaluationAnalysis";
import SimulateCard from "../ResponsibilityCards/Simulate";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";

export default function CoordinatorResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            <DashboardCard invertColors />
            <NationalRankingCard invertColors />
            <SimulateCard invertColors />
            <ProcessManagementCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <CandidatesCard invertColors />
            <RecruitmentCard invertColors />
            <OrganizationalChartCard invertColors />
            <PerformanceEvaluationCard invertColors />
        </ResponsibilityContainer>
    );
}
