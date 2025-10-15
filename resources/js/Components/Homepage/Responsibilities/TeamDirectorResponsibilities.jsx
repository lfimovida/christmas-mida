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
import AnalisePerfromanceCard from "../ResponsibilityCards/Performance";

export default function TeamDirectorResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <SimulateCard invertColors />
                <DashboardCard invertColors />
                <EmitProposalsCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <ProductionCard invertColors />
                <RecruitmentCard invertColors />
                <OrganizationalChartCard invertColors />
                <AnalisePerfromanceCard invertColors specificRoute="performance.analysis-directors" />
                <NationalRankingCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
