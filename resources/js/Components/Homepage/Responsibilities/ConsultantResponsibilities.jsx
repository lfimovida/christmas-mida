import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import LeadCenterCard from "../ResponsibilityCards/LeadCenter";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import CreditCard from "../ResponsibilityCards/Credit";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import MyPostTrainingFollowupCard from "../ResponsibilityCards/MyPostTrainingFollowup";
import ClientAnniversariesCard from "../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";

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
            <LeadCenterCard invertColors />
            <EmitProposalsCard invertColors />
            {/* LF-1403 — um só «Rever» (seguros + crédito); a quem só entra em
                /processos continua a mostrar «Processos de Crédito». */}
            <ReviewProposalsCard invertColors withCredit />
            <RealEstateProcessesCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <CreditCard invertColors />
            <NationalRankingCard invertColors />
            {/* LF-100195 — guarda-se sozinho (routeAccess.organograma). */}
            <OrganizationalChartCard invertColors />
            <ClientAnniversariesCard invertColors />
            {/* Beside Aniversários: the two /lembretes lists, both scoped to the
                viewer's own book by AtRiskPolicyService::scopeFor(). */}
            <PoliciesAtRiskCard invertColors />
            {showPostTrainingFollowup && <MyPostTrainingFollowupCard invertColors />}
        </ResponsibilityContainer>
    );
}
