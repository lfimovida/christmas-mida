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

export default function CoordinatorResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard invertColors />
                <NationalRankingCard invertColors />
                <SimulateCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <CandidatesCard invertColors />
                <RecruitmentCard invertColors />
                <OrganizationalChartCard invertColors />
                <PerformanceEvaluationCard invertColors specificRoute="performance.analysis-district-directors" />
                <EvaluationAnalysisCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
