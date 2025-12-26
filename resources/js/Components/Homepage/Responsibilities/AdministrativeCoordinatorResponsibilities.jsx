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
import { isGodMode } from "@/Utils/featureFlags";

export default function AdministrativeCoordinatorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <DashboardCard invertColors />}
            <SimulateCard invertColors />
            <ReviewProposalsCard invertColors />
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            {hasDocumentsManagementAccess(user) && <DocumentsManagementCard invertColors />}
            {hasDocumentsManagementAccess(user) && <VouchersManagementCard invertColors />}
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            {isGodMode() && <DelayedPaymentsCard invertColors />}
            <EmitProposalsCard invertColors />
            {isGodMode() && <CustomerSupportCard invertColors />}
            <ContractsCard invertColors />
        </ResponsibilityContainer>
    );
}
