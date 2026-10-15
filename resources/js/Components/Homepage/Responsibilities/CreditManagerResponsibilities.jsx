import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
// import ClientsCard from "../ResponsibilityCards/Clients";
// import SimulationComparisonCard from "../ResponsibilityCards/SimulationComparison";
import CreditIntermediationCard from "../ResponsibilityCards/CreditIntermediation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";
import EmitFundingCard from "../ResponsibilityCards/EmitFunding";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import SimulateCard from "../ResponsibilityCards/Simulate";
import RequiredDocumentsCard from "../ResponsibilityCards/RequiredDocuments";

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
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            <SimulateCard invertColors />
            {/* LF-1494: the documents each financing type asks for. */}
            <RequiredDocumentsCard invertColors />
        </ResponsibilityContainer>
    );
}
