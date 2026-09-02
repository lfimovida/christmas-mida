import { usePage } from "@inertiajs/react";
import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import PerformanceEvaluationCard from "../ResponsibilityCards/PerformanceEvaluation";
import SimulateCard from "../ResponsibilityCards/Simulate";
import SimulationsCard from "../ResponsibilityCards/Simulations";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import EmitFundingCard from "../ResponsibilityCards/EmitFunding";
import CreditCard from "../ResponsibilityCards/Credit";
import EquipaCard from "../ResponsibilityCards/Equipa";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";
import CreditLeadsCard from "../ResponsibilityCards/CreditLeads";

// Gestor(a) de Crédito (team-scoped). Always credit-focused; the insurance cards
// (Simular / Ver Simulações / Rever / Emitir) self-hide when the Gestora is flagged
// credit-only (can_access_insurance === false) and only appear for a Gestora who
// also carries personal insurance production. "Emitir Financiamento" is the exact
// inverse: it shows ONLY in the credit-only case, so she never sees two entries
// into the same wizard. Data scoping to her own team is enforced server-side.
export default function CreditTeamManagerResponsibilities() {
    const creditLeadsVisible = usePage().props.creditLeadsVisible;

    // Exact inverse of the EmitProposals guard, so the two are mutually
    // exclusive: whichever way in she has, she has exactly one. `=== false`
    // matches EmitProposals, so a missing flag leaves the insurance card
    // showing and this one hidden — never both, and never neither.
    const user = usePage().props?.auth?.user;
    const isCreditOnly = user?.can_access_insurance === false;

    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <ProcessManagementCard invertColors />
            <BancosMutuantesCard invertColors />
            <SimulateCard invertColors />
            <SimulationsCard invertColors />
            <ReviewProposalsCard invertColors />
            <EmitProposalsCard invertColors />
            {isCreditOnly && <EmitFundingCard invertColors />}
            <CreditCard invertColors />
            <PerformanceEvaluationCard invertColors />
            <EquipaCard invertColors />
            <NationalRankingCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <CreditSimulatorCard invertColors />
            {/* LF-1131 — só aparece a quem o servidor deixa entrar
                (creditLeadsVisible): a Super Gestor(a) de Crédito por papel,
                os restantes só quando têm leads atribuídas. */}
            {creditLeadsVisible && <CreditLeadsCard invertColors />}
        </ResponsibilityContainer>
    );
}
