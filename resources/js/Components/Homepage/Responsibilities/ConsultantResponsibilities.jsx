import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CreditCard from "../ResponsibilityCards/Credit";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import ClientAnniversariesCard from "../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";
import SincronizacaoRVSCard from "../ResponsibilityCards/SincronizacaoRVS";
import { isGodMode } from "@/Utils/featureFlags";

export default function ConsultantResponsibilities() {
    // The follow-up card is only useful for the 30 days right after the
    // consultant finishes training; outside that window it just adds noise.
    // Server-side route guard keeps direct URL access in sync.
    const showPostTrainingFollowup = usePage().props.postTrainingFollowupVisible;

    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <SimulateCard invertColors />
            <SimulationsCard invertColors />
            <EmitProposalsCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <CreditCard invertColors />
            {isGodMode() && <ClientAnniversariesCard invertColors />}
            {isGodMode() && <PoliciesAtRiskCard invertColors />}
            {isGodMode() && <SincronizacaoRVSCard invertColors />}
            {showPostTrainingFollowup && <MyPostTrainingFollowupCard invertColors />}
        </ResponsibilityContainer>
    );
}
