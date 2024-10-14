import ResponsibilityContainer from "../../ResponsibilityContainer";
import AnnouncementsCard from "../../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../../ResponsibilityCards/ProductivityCampaigns";

export default function MarketingResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <AnnouncementsCard />
            <ProductivityCampaignsCard />
        </ResponsibilityContainer>
    );
}
