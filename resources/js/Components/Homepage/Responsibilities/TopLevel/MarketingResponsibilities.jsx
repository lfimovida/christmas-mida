import ResponsibilityContainer from "../../ResponsibilityContainer";
import AnnouncementsCard from "../../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../../ResponsibilityCards/ProductivityCampaigns";
import NewsManagementCard from "../../ResponsibilityCards/NewsManagement";
import LeadsCard from "../../ResponsibilityCards/Leads";
import { hasNewsManagementAccess, isCEO } from "@/Utils/permissions";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import MarketingStudioCard from "../../ResponsibilityCards/MarketingStudio";

export default function MarketingResponsibilities({ isOpen, user }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<AnnouncementsCard />}
            <ProductivityCampaignsCard />
            <NationalRankingCard />
            {hasNewsManagementAccess(user) && <NewsManagementCard />}
            {/* LF-100241 — the Marketing Director's leads dashboard, for the CEO. */}
            {isCEO(user) && <LeadsCard />}
            {/* LF-1558 — Estúdio (imagens por IA). */}
            <MarketingStudioCard />
        </ResponsibilityContainer>
    );
}
