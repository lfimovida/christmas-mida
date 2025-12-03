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
import DocumentsManagementCard from "../ResponsibilityCards/DocumentsManagement";
import VouchersManagementCard from "../ResponsibilityCards/VouchersManagement";
import { hasStaffManagementAccess } from "@/Utils/permissions";
import { hasDocumentsManagementAccess } from "@/Utils/permissions";

export default function AdministrativeCoordinatorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            <SimulateCard invertColors />
            <DashboardCard invertColors />
            <ReviewProposalsCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            {hasDocumentsManagementAccess(user) && <DocumentsManagementCard invertColors />}
            {hasDocumentsManagementAccess(user) && <VouchersManagementCard invertColors />}
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            <DelayedPaymentsCard invertColors />
            <EmitProposalsCard invertColors />
            <CustomerSupportCard invertColors />
            <ContractsCard invertColors />
        </ResponsibilityContainer>
    );
}
