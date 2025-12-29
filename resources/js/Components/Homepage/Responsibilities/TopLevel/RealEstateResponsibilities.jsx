import ResponsibilityContainer from "../../ResponsibilityContainer";
import HousesCard from "../../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../../ResponsibilityCards/RealEstateAnalytics";
import { hasHousingManagementAccess } from "@/Utils/permissions";

export default function RealEstateResponsibilities({ isOpen, user }) {
    const canManageHousing = hasHousingManagementAccess(user);
    
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {canManageHousing && <HousesCard />}
            {canManageHousing && <RealEstateSettingsCard />}
            {canManageHousing && <RealEstateAnalyticsCard />}
        </ResponsibilityContainer>
    );
}





