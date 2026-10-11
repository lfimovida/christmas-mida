import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import SimulateCard from "../ResponsibilityCards/Simulate";
import LeadCenterCard from "../ResponsibilityCards/LeadCenter";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import RecruitmentCard from "../ResponsibilityCards/Recruitment";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import CreditCard from "../ResponsibilityCards/Credit";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import MyContractCard from "../ResponsibilityCards/MyContract";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import ClientAnniversariesCard from "../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";

export default function JuniorDistrictDirectorResponsibilities({ user }) {
    // The personal follow-up card is only useful for the 30 days right after
    // the user's own training ended; outside that window it just adds noise.
    const showPostTrainingFollowup = usePage().props.postTrainingFollowupVisible;

    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            {<NationalRankingCard invertColors />}
            <SimulateCard invertColors />
            <LeadCenterCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <RealEstateProcessesCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {/* LF-1398: lista de candidatos + adicionar (DDJ recruta DE ou consultores). */}
            {<RecruitmentCard user={user} invertColors />}
            {<OrganizationalChartCard invertColors />}
            <PerformanceEvaluationCard invertColors />
            <CreditCard invertColors />
            <ClientAnniversariesCard invertColors />
            {/* Beside Aniversários: the two /lembretes lists, both scoped to the
                viewer's own book plus the team's. */}
            <PoliciesAtRiskCard invertColors />
            <StaffRegistrationsCard invertColors />
            {showPostTrainingFollowup && <MyPostTrainingFollowupCard invertColors />}
            {/* LF-1161 — o próprio contrato, em leitura, depois da conversão. */}
            <MyContractCard invertColors />
            <PostTrainingFollowupCard invertColors />
        </ResponsibilityContainer>
    );
}
