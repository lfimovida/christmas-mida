import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function RealEstateAnalyticsCard({ ...props }) {
    // LF-100338 — só a quem HousingManagementAccess deixa entrar (o Coordenador e o CN eram mandados para a página inicial).
    if (!useRouteAccess("realEstateAnalytics")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title="Estatísticas Imobiliário"
            onClick={route("admin.real-estate.analytics")}
            {...props}
        />
    );
}
