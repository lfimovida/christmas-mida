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
import { hasStaffManagementAccess } from "@/Utils/permissions";

export default function MarketingDirectorResponsibilities({ user }) {
    return (
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard invertColors />
                <DocumentsCard invertColors />
                <CalendarCard invertColors />
                <NationalRankingCard invertColors />
                <LeadsCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <SettingsCard invertColors />
                {hasStaffManagementAccess(user) && <StaffRegistrationsCard invertColors />}
                <AnnouncementsCard invertColors />
                <ProductivityCampaignsCard invertColors />
                <OrganizationalChartCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
