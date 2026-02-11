import ResponsibilityContainer from "../../ResponsibilityContainer";
import AnnouncementsCard from "../../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../../ResponsibilityCards/ProductivityCampaigns";
import NewsManagementCard from "../../ResponsibilityCards/NewsManagement";
import { hasNewsManagementAccess } from "@/Utils/permissions";

export default function MarketingResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<AnnouncementsCard />}
            <ProductivityCampaignsCard />
            {hasNewsManagementAccess(user) && <NewsManagementCard />}
        </ResponsibilityContainer>
    );
}
