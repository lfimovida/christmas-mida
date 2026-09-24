import { HouseIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function HousesCard({ ...props }) {
    // LF-100338 — só a quem HousingManagementAccess deixa entrar (o Coordenador e o CN eram mandados para a página inicial).
    if (!useRouteAccess("housingManagement")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={HouseIcon}
            title="Casas"
            onClick={route("admin.houses.index")}
            {...props}
        />
    );
}
