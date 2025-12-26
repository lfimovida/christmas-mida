import ResponsibilityContainer from "../../ResponsibilityContainer";
import AnnouncementsCard from "../../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../../ResponsibilityCards/ProductivityCampaigns";
import NewsManagementCard from "../../ResponsibilityCards/NewsManagement";
import { hasNewsManagementAccess } from "@/Utils/permissions";
import { isGodMode } from "@/Utils/featureFlags";

export default function MarketingResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {isGodMode() && <AnnouncementsCard />}
            <ProductivityCampaignsCard />
            {hasNewsManagementAccess(user) && <NewsManagementCard />}
        </ResponsibilityContainer>
    );
}
