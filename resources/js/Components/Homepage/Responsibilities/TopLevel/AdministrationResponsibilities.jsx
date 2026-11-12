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
import RequiredDocumentsCard from "../../ResponsibilityCards/RequiredDocuments";
import PostTrainingFollowupCard from "../../ResponsibilityCards/PostTrainingFollowup";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import ResponsibilityCard from "../../ResponsibilityCard";
import { FaBookOpen, FaCube, FaDatabase } from "react-icons/fa";
import { usePage } from "@inertiajs/react";
import MidaMeetingsCard from "../../ResponsibilityCards/MidaMeetings";

export default function AdministrationResponsibilities({ isOpen, user, userRole }) {
    const { canManageMidaVisualAssets = false } = usePage().props;
    const getAdministrationDashboardTile = () => (
        <>
            Dashboard<br></br>Administrativa
        </>
    );

    const isCEO = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin';
    });

    const isSuperAdmin = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'SuperAdmin';
    });

    const canManageHomepageContent = user?.roles?.some(role => {
        const roleName = typeof role === 'string' ? role : role?.name;
        return roleName === 'CEO' || roleName === 'SuperAdmin' || roleName === 'MarketingDirector';
    });

    const isAdministrativeCoordinator = userRole === 'AdministrativeCoordinator';

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <MidaMeetingsCard />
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
            {isSuperAdmin && <ResponsibilityCard Icon={FaDatabase} title="Fontes da Mida" onClick={route("admin.mida.sources.index")} />}
            {/* LF-1737 — o texto e a fotografia que a Mida conta quando lhe perguntam pela sua história. */}
            {(isCEO || isSuperAdmin) && <ResponsibilityCard Icon={FaBookOpen} title="História da Mida" onClick={route("admin.mida.history.edit")} />}
            {canManageMidaVisualAssets && <ResponsibilityCard Icon={FaCube} title="Assets visuais da Mida" onClick={route("admin.mida-assets.index")} />}
            {isCEO && <CreditSimulatorSettingsCard />}
            {/* Stays here, and not under Gestão Imobiliário, because the screen
                governs BOTH checklists — the property one and the funding one.
                Filing it under real estate would say it is a real-estate
                setting, and whoever needed to change the credit checklist would
                look in the wrong area (Ricardo, 22/09/2026, reverting the move
                made earlier the same day). */}
            {isCEO && <RequiredDocumentsCard />}
            {isCEO && <PostTrainingFollowupCard />}
        </ResponsibilityContainer>
    );
}
