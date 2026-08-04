import ResponsibilityContainer from "../../ResponsibilityContainer";
import AnnouncementsCard from "../../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../../ResponsibilityCards/ProductivityCampaigns";
import NewsManagementCard from "../../ResponsibilityCards/NewsManagement";
import { hasNewsManagementAccess } from "@/Utils/permissions";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";

export default function MarketingResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<AnnouncementsCard />}
            <ProductivityCampaignsCard />
            <NationalRankingCard />
            {hasNewsManagementAccess(user) && <NewsManagementCard />}
        </ResponsibilityContainer>
    );
}
