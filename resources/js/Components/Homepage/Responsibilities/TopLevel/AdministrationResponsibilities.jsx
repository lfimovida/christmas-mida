import ResponsibilityContainer from "../../ResponsibilityContainer";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import CustomerSupportCard from "../../ResponsibilityCards/CustomerSupport";
import ReviewProposalsCard from "../../ResponsibilityCards/ReviewProposals";
import ContractsCard from "../../ResponsibilityCards/Contracts";
import EmailSettingsCard from "../../ResponsibilityCards/EmailSettings";
import MarketingConsentsCard from "../../ResponsibilityCards/MarketingConsents";
import GeneralSettingsCard from "../../ResponsibilityCards/GeneralSettings";
import CreditSimulatorSettingsCard from "../../ResponsibilityCards/CreditSimulatorSettings";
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
            {/* "Pagamentos em Atraso" was here, pointing at /em-breve. The client
                told us it names the same thing as "Apólices em Risco", which this
                same homepage already offers — working — under Gestão Financeira.
                Two cards for one subject, one of them dead: the old name goes. */}
            <NationalRankingCard />
            {isCEO && <EmailSettingsCard />}
            {canManageHomepageContent && <MarketingConsentsCard />}
            {canManageHomepageContent && <HomepageContentCard />}
            {isCEO && <GeneralSettingsCard />}
            {isCEO && <CreditSimulatorSettingsCard />}
            {/* «Documentos Exigidos» moved to Gestão Imobiliário (Ricardo,
                22/09/2026): it is opened from the property checklist far more
                often than from here, and that is where people look for it. */}
            {isCEO && <PostTrainingFollowupCard />}
        </ResponsibilityContainer>
    );
}
