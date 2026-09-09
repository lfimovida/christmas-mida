import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import ProductionCard from "../ResponsibilityCards/Production";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import CreditCard from "../ResponsibilityCards/Credit";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import ClientAnniversariesCard from "../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

export default function TeamDirectorResponsibilities({ user }) {
    // The personal follow-up card is only useful for the 30 days right after
    // the user's own training ended; outside that window it just adds noise.
    const showPostTrainingFollowup = usePage().props.postTrainingFollowupVisible;

    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <SimulateCard invertColors />
            <EmitProposalsCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <RealEstateProcessesCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {<ProductionCard invertColors />}
            {<RecruitmentCard invertColors />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
            {<OrganizationalChartCard invertColors />}
            <PerformanceEvaluationCard invertColors />
            {<NationalRankingCard invertColors />}
            <CreditCard invertColors />
            <ClientAnniversariesCard invertColors />
            {/* Beside Aniversários: the two /lembretes lists, both scoped to the
                viewer's own book plus the team's. */}
            <PoliciesAtRiskCard invertColors />
            {showPostTrainingFollowup && <MyPostTrainingFollowupCard invertColors />}
            <PostTrainingFollowupCard invertColors />
            <StaffRegistrationsCard invertColors />
            <CreditSimulatorCard invertColors />
        </ResponsibilityContainer>
    );
}
