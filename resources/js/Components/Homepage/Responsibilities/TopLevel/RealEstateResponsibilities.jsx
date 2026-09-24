import ResponsibilityContainer from "../../ResponsibilityContainer";
import RealEstateProcessesCard from "../../ResponsibilityCards/RealEstateProcesses";
import HousesCard from "../../ResponsibilityCards/Houses";
import RealEstateSettingsCard from "../../ResponsibilityCards/RealEstateSettings";
import RealEstateAnalyticsCard from "../../ResponsibilityCards/RealEstateAnalytics";

// LF-100338 — cada cartão decide sozinho, pela guarda da sua rota
// (routeAccess ← HousingManagementAccess). A lista local de papéis que estava
// aqui incluía o Coordenador e o CN, que a rota manda para a página inicial.
export default function RealEstateResponsibilities({ isOpen }) {
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <RealEstateProcessesCard />
            <HousesCard />
            <RealEstateSettingsCard />
            <RealEstateAnalyticsCard />
        </ResponsibilityContainer>
    );
}
