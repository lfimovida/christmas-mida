import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import CreditIntermediationCard from "../ResponsibilityCards/CreditIntermediation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";
import EmitFundingCard from "../ResponsibilityCards/EmitFunding";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import SimulateCard from "../ResponsibilityCards/Simulate";
import RequiredDocumentsCard from "../ResponsibilityCards/RequiredDocuments";
import LeadsCard from "../ResponsibilityCards/Leads";

export default function CreditManagerResponsibilities() {

    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            {/* <ClientsCard invertColors /> */}
            <ProcessManagementCard invertColors />
            <BancosMutuantesCard invertColors />
            <EmitFundingCard invertColors />
            {/* <SimulationComparisonCard invertColors /> */}
            <NationalRankingCard invertColors />
            {/* LF-1931 (Francisco 17/11 #26) — abre /painel/leads, que já lhe desenha as Leads (LF-1796). */}
            <LeadsCard invertColors />
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <SimulateCard invertColors />
            {/* LF-1494: the documents each financing type asks for. */}
            <RequiredDocumentsCard invertColors />
        </ResponsibilityContainer>
    );
}
