import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
// import ClientsCard from "../ResponsibilityCards/Clients";
// import SimulationComparisonCard from "../ResponsibilityCards/SimulationComparison";
import CreditIntermediationCard from "../ResponsibilityCards/CreditIntermediation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import BancosMutuantesCard from "../ResponsibilityCards/BancosMutuantes";

export default function CreditManagerResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            {/* <ClientsCard invertColors /> */}
            <ProcessManagementCard invertColors />
            <BancosMutuantesCard invertColors />
            {/* <SimulationComparisonCard invertColors /> */}
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
        </ResponsibilityContainer>
    );
}
