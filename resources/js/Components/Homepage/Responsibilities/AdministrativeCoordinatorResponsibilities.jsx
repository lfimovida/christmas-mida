import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import SimulateCard from "../ResponsibilityCards/Simulate";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import InternalRegistrationsCard from "../ResponsibilityCards/InternalRegistrations";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import CustomerSupportCard from "../ResponsibilityCards/CustomerSupport";
import ContractsCard from "../ResponsibilityCards/Contracts";
import DelayedPaymentsCard from "../ResponsibilityCards/DelayedPayments";

export default function AdministrativeCoordinatorResponsibilities() {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <SimulateCard invertColors />
                <DashboardCard invertColors />
                <ReviewProposalsCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <InternalRegistrationsCard invertColors />
                <DelayedPaymentsCard invertColors />
                <EmitProposalsCard invertColors />
                <CustomerSupportCard invertColors />
                <ContractsCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
