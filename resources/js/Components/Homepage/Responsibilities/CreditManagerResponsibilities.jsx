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
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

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
            <CreditSimulatorCard invertColors />
        </ResponsibilityContainer>
    );
}
