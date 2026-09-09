import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import EvaluationAnalysisCard from "../ResponsibilityCards/EvaluationAnalysis";
import SimulateCard from "../ResponsibilityCards/Simulate";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import { hasStaffManagementAccess } from "@/Utils/permissions";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function CoordinatorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            {<NationalRankingCard invertColors />}
            <SimulateCard invertColors />
            <ProcessManagementCard invertColors />
            <RealEstateProcessesCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {<RecruitmentCard invertColors />}
            {<OrganizationalChartCard invertColors />}
            <PerformanceEvaluationCard invertColors />
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
            <PostTrainingFollowupCard invertColors />
            <CreditSimulatorCard invertColors />
        </ResponsibilityContainer>
    );
}
