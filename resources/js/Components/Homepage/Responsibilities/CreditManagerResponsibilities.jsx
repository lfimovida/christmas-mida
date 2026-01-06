import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
// import ClientsCard from "../ResponsibilityCards/Clients";
// import SimulationComparisonCard from "../ResponsibilityCards/SimulationComparison";
import CreditIntermediationCard from "../ResponsibilityCards/CreditIntermediation";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { isGodMode } from "@/Utils/featureFlags";

export default function CreditManagerResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <DashboardCard invertColors />}
            {/* <ClientsCard invertColors /> */}
            <ProcessManagementCard invertColors />
            {/* <SimulationComparisonCard invertColors /> */}
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
