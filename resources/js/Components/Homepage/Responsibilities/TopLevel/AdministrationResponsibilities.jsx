import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import DelayedPaymentsCard from "../../ResponsibilityCards/DelayedPayments";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";
import GeneralSettingsCard from "../../ResponsibilityCards/GeneralSettings";
import HomepageContentCard from "../../ResponsibilityCards/HomepageContent";
import PostTrainingFollowupCard from "../../ResponsibilityCards/PostTrainingFollowup";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";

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
            {<DashboardCard
                title={getAdministrationDashboardTile()}
                specificRoute="dashboard.analyse"
            />}
            {<CustomerSupportCard />}
            <ReviewProposalsCard />
            {<ContractsCard />}
            {<DelayedPaymentsCard />}
            <NationalRankingCard />
            {isCEO && <EmailSettingsCard />}
            {canManageHomepageContent && <HomepageContentCard />}
            {isCEO && <GeneralSettingsCard />}
            {isCEO && <PostTrainingFollowupCard />}
        </ResponsibilityContainer>
    );
}
