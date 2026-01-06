import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import DocumentsManagementCard from "../ResponsibilityCards/DocumentsManagement";
import SimulateCard from "../ResponsibilityCards/Simulate";
import EmitProposalsCard from "../ResponsibilityCards/EmitProposals";
import ProcessManagementCard from "../ResponsibilityCards/ProcessManagement";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { hasDocumentsManagementAccess } from "@/Utils/permissions";
import { isGodMode } from "@/Utils/featureFlags";

export default function AdministrativeCoordinatorResponsibilities({ user }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );

    return (
        <div className="flex flex-wrap justify-center gap-4 sm:gap-6 md:gap-8 px-4">
            {isGodMode() && <DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
                invertColors
            />}
            <SimulateCard invertColors />
            <EmitProposalsCard invertColors />
            <ReviewProposalsCard invertColors />
            <ProcessManagementCard invertColors />
            <StaffRegistrationsCard invertColors />
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            {hasDocumentsManagementAccess(user) && <DocumentsManagementCard invertColors />}
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </div>
    );
}
