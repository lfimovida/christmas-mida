import ResponsibilityContainer from "../../ResponsibilityContainer";
import HousesCard from "../../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../../ResponsibilityCards/RealEstateAnalytics";
import RealEstateProcessesCard from "../../ResponsibilityCards/RealEstateProcesses";
import { hasHousingManagementAccess, hasRealEstateProcessesAccess } from "@/Utils/permissions";

export default function RealEstateResponsibilities({ isOpen, user }) {
    const canManageHousing = hasHousingManagementAccess(user);
    const canSeeProcesses = hasRealEstateProcessesAccess(user);
    
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {canSeeProcesses && <RealEstateProcessesCard />}
            {canManageHousing && <HousesCard />}
            {canManageHousing && <RealEstateSettingsCard />}
            {canManageHousing && <RealEstateAnalyticsCard />}
        </ResponsibilityContainer>
    );
}





