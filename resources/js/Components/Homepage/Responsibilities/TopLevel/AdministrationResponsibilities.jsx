import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import DelayedPaymentsCard from "../../ResponsibilityCards/DelayedPayments";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";
import GeneralSettingsCard from "../../ResponsibilityCards/GeneralSettings";
import HomepageContentCard from "../../ResponsibilityCards/HomepageContent";
import { isGodMode } from "@/Utils/featureFlags";

export default function AdministrationResponsibilities({ isOpen, user, userRole }) {
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );

    const isCEO = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin';
    });

    const canManageHomepageContent = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin' || roleName === 'MarketingDirector';
    });

    const isAdministrativeCoordinator = userRole === 'AdministrativeCoordinator';

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {isGodMode() && <DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
            />}
            {isGodMode() && <CustomerSupportCard />}
            <ReviewProposalsCard />
            {isGodMode() && <ContractsCard />}
            {isGodMode() && <DelayedPaymentsCard />}
            {isCEO && <EmailSettingsCard />}
            {canManageHomepageContent && <HomepageContentCard />}
            {isCEO && <GeneralSettingsCard />}
        </ResponsibilityContainer>
    );
}
