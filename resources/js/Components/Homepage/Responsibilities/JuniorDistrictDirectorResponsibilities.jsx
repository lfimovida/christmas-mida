import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import CreditCard from "../ResponsibilityCards/Credit";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { isGodMode } from "@/Utils/featureFlags";
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function JuniorDistrictDirectorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <DashboardCard invertColors />}
            {isGodMode() && <NationalRankingCard invertColors />}
            <SimulateCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            {isGodMode() && <RecruitmentCard invertColors />}
            {isGodMode() && <OrganizationalChartCard invertColors />}
            <PerformanceEvaluationCard invertColors />
            <CreditCard invertColors />
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            <MyPostTrainingFollowupCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
