import ResponsibilityContainer from "../ResponsibilityContainer";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import HousesCard from "../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../ResponsibilityCards/RealEstateAnalytics";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import CreditSimulatorCard from "../ResponsibilityCards/CreditSimulator";

/**
 * Homepage do Gestor(a) de Imobiliário (LF-1166): o papel já existia no
 * RolesSeeder, mas não tinha página — o HomepageController renderiza
 * `Homepage/{papel}` e este ficheiro não existia.
 */
export default function RealEstateManagerResponsibilities() {
    return (
        <ResponsibilityContainer isOpen>
            <RealEstateProcessesCard invertColors />
            <HousesCard invertColors />
            <RealEstateSettingsCard invertColors />
            <RealEstateAnalyticsCard invertColors />
            <DocumentsCard invertColors />
            <CalendarCard invertColors />
            <CreditSimulatorCard invertColors />
        </ResponsibilityContainer>
    );
}
