import ResponsibilityContainer from "../../ResponsibilityContainer";
import HousesCard from "../../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../../ResponsibilityCards/RealEstateAnalytics";
import RealEstateProcessesCard from "../../ResponsibilityCards/RealEstateProcesses";
import RequiredDocumentsCard from "../../ResponsibilityCards/RequiredDocuments";
import { hasHousingManagementAccess, hasRealEstateProcessesAccess } from "@/Utils/permissions";

export default function RealEstateResponsibilities({ isOpen, user }) {
    const canManageHousing = hasHousingManagementAccess(user);
    const canSeeProcesses = hasRealEstateProcessesAccess(user);
    // Same gate the route carries (RequiredDocumentsSettingsAccess): CEO and
    // SuperAdmin only. The screen governs the funding checklist too, so it is
    // not real-estate-only — it just lives where it is reached from.
    const canEditRequiredDocuments = user?.roles?.some((role) => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin';
    });
    
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {canSeeProcesses && <RealEstateProcessesCard />}
            {canManageHousing && <HousesCard />}
            {canManageHousing && <RealEstateSettingsCard />}
            {canManageHousing && <RealEstateAnalyticsCard />}
            {canEditRequiredDocuments && <RequiredDocumentsCard />}
        </ResponsibilityContainer>
    );
}





