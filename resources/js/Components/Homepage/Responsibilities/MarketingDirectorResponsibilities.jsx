import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import LeadsCard from "../ResponsibilityCards/Leads";
import SettingsCard from "../ResponsibilityCards/Settings";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import AnnouncementsCard from "../ResponsibilityCards/Announcements";
import ProductivityCampaignsCard from "../ResponsibilityCards/ProductivityCampaigns";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import NewsManagementCard from "../ResponsibilityCards/NewsManagement";
import PostTrainingFollowupCard from "../ResponsibilityCards/PostTrainingFollowup";
import EmailSettingsCard from "../ResponsibilityCards/EmailSettings";
import HomepageContentCard from "../ResponsibilityCards/HomepageContent";
import HousesCard from "../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../ResponsibilityCards/RealEstateAnalytics";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { hasStaffManagementAccess, hasNewsManagementAccess } from "@/Utils/permissions";
import { isGodMode } from "@/Utils/featureFlags";

export default function MarketingDirectorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <DashboardCard invertColors />}
            <DocumentsCard invertColors />
            {isGodMode() && <CalendarCard invertColors />}
            {isGodMode() && <NationalRankingCard invertColors />}
            {isGodMode() && <LeadsCard invertColors />}
            {isGodMode() && <SettingsCard invertColors />}
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            {hasNewsManagementAccess(user) && <NewsManagementCard invertColors />}
            {isGodMode() && <AnnouncementsCard invertColors />}
            {isGodMode() && <ProductivityCampaignsCard invertColors onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Campanhas de Produtividade")}`} />}
            {isGodMode() && <OrganizationalChartCard invertColors />}
            <PostTrainingFollowupCard invertColors />
            <EmailSettingsCard invertColors />
            <HomepageContentCard invertColors />
            <HousesCard invertColors />
            <RealEstateSettingsCard invertColors />
            <RealEstateAnalyticsCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
