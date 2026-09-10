import { usePage } from "@inertiajs/react";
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

    const canSeeCreditLeads = usePage().props.creditLeadsVisible;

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
            {isCEO && <PostTrainingFollowupCard />}
            {/* LF-1131 — a condição é a do SERVIDOR, partilhada como
                `creditLeadsVisible` (CreditLeadsManagementAccess::canAccess):
                os papéis com acesso total OU quem tem leads atribuídas. Assim
                deixa de haver duas listas de papéis a divergir uma da outra. */}
            {canSeeCreditLeads && <CreditLeadsCard />}
        </ResponsibilityContainer>
    );
}
