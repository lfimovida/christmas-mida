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
import EmailSettingsCard from "../ResponsibilityCards/EmailSettings";
import MarketingConsentsCard from "../ResponsibilityCards/MarketingConsents";
import HomepageContentCard from "../ResponsibilityCards/HomepageContent";
import HousesCard from "../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../ResponsibilityCards/RealEstateAnalytics";
import { hasNewsManagementAccess } from "@/Utils/permissions";
import SimulateCard from "../ResponsibilityCards/Simulate";
import MarketingStudioCard from "../ResponsibilityCards/MarketingStudio";

export default function MarketingDirectorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            {<DashboardCard invertColors />}
            <DocumentsCard invertColors />
            {<CalendarCard invertColors />}
            {<NationalRankingCard invertColors />}
            {<LeadsCard invertColors />}
            {<SettingsCard invertColors />}
            <StaffRegistrationsCard invertColors />
            {hasNewsManagementAccess(user) && <NewsManagementCard invertColors />}
            {<AnnouncementsCard invertColors />}
            {<ProductivityCampaignsCard invertColors onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Campanhas de Produtividade")}`} />}
            {<OrganizationalChartCard invertColors />}
            <EmailSettingsCard invertColors />
            <MarketingConsentsCard invertColors />
            <HomepageContentCard invertColors />
            <HousesCard invertColors />
            <RealEstateSettingsCard invertColors />
            <RealEstateAnalyticsCard invertColors />
            <SimulateCard invertColors />
            <MarketingStudioCard invertColors />
        </ResponsibilityContainer>
    );
}
