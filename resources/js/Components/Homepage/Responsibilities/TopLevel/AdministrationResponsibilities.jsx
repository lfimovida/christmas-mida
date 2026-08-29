import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";
import GeneralSettingsCard from "../../ResponsibilityCards/GeneralSettings";
import HomepageContentCard from "../../ResponsibilityCards/HomepageContent";
import PostTrainingFollowupCard from "../../ResponsibilityCards/PostTrainingFollowup";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import CreditLeadsCard from "../../ResponsibilityCards/CreditLeads";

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
            {/* "Pagamentos em Atraso" was here, pointing at /em-breve. The client
                told us it names the same thing as "Apólices em Risco", which this
                same homepage already offers — working — under Gestão Financeira.
                Two cards for one subject, one of them dead: the old name goes. */}
            <NationalRankingCard />
            {isCEO && <EmailSettingsCard />}
            {canManageHomepageContent && <HomepageContentCard />}
            {isCEO && <GeneralSettingsCard />}
            {isCEO && <PostTrainingFollowupCard />}
            {/* LF-1131 — mesma condição que o servidor impõe
                (CreditLeadsManagementAccess: CEO/SuperAdmin). Se a lista de
                papéis lá mudar, esta condição muda com ela. */}
            {isCEO && <CreditLeadsCard />}
        </ResponsibilityContainer>
    );
}
