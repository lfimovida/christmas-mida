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
import { hasStaffManagementAccess, hasNewsManagementAccess } from "@/Utils/permissions";

export default function MarketingDirectorResponsibilities({ user }) {
    return (
        <ResponsibilityContainer isOpen>
            <DashboardCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <NationalRankingCard invertColors />
            <LeadsCard invertColors />
            <SettingsCard invertColors />
            {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
            {hasNewsManagementAccess(user) && <NewsManagementCard invertColors />}
            <AnnouncementsCard invertColors />
            <ProductivityCampaignsCard invertColors />
            <OrganizationalChartCard invertColors />
            <PostTrainingFollowupCard invertColors />
        </ResponsibilityContainer>
    );
}
