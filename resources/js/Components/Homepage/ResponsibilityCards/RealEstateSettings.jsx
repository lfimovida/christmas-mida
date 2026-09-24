import { SettingsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function RealEstateSettingsCard({ ...props }) {
    // LF-100338 — só a quem HousingManagementAccess deixa entrar (o Coordenador e o CN eram mandados para a página inicial).
    if (!useRouteAccess("realEstateSettings")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={SettingsIcon}
            title="Configurações Imobiliário"
            onClick={route("admin.real-estate.settings")}
            {...props}
        />
    );
}
