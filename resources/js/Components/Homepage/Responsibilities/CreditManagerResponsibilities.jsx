import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ClientsCard from "../ResponsibilityCards/Clients";
import SimulationComparisonCard from "../ResponsibilityCards/SimulationComparison";
import CreditIntermediationCard from "../ResponsibilityCards/CreditIntermediation";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";

export default function CreditManagerResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard invertColors />
                <ClientsCard invertColors />
                <CreditIntermediationCard invertColors />
                <ReviewProposalsCard title="Rever Financiamentos" invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <SimulationComparisonCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
