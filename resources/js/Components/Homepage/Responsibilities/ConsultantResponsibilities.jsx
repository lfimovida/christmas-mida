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
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import ClientAnniversariesCard from "../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";
import CreditLeadsCard from "../ResponsibilityCards/CreditLeads";

export default function ConsultantResponsibilities() {
    const creditLeadsVisible = usePage().props.creditLeadsVisible;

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
            <RealEstateProcessesCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <CreditCard invertColors />
            <NationalRankingCard invertColors />
            <ClientAnniversariesCard invertColors />
            {/* Beside Aniversários: the two /lembretes lists, both scoped to the
                viewer's own book by AtRiskPolicyService::scopeFor(). */}
            <PoliciesAtRiskCard invertColors />
            {showPostTrainingFollowup && <MyPostTrainingFollowupCard invertColors />}
            <CreditSimulatorCard invertColors />
            {/* LF-1131 — só aparece a quem o servidor deixa entrar
                (creditLeadsVisible): a Super Gestor(a) de Crédito por papel,
                os restantes só quando têm leads atribuídas. */}
            {creditLeadsVisible && <CreditLeadsCard invertColors />}
        </ResponsibilityContainer>
    );
}
