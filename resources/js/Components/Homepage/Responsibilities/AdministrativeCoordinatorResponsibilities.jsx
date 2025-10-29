import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import SimulateCard from "../ResponsibilityCards/Simulate";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import CustomerSupportCard from "../ResponsibilityCards/CustomerSupport";
import ContractsCard from "../ResponsibilityCards/Contracts";
import DelayedPaymentsCard from "../ResponsibilityCards/DelayedPayments";
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function AdministrativeCoordinatorResponsibilities({ user }) {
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
                {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
                <DelayedPaymentsCard invertColors />
                <EmitProposalsCard invertColors />
                <CustomerSupportCard invertColors />
                <ContractsCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
