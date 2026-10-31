import { OrganizationChartIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

// LF-100195 — só os papéis que gerem a equipa leem o organograma. O cartão
// segue `routeAccess.organograma` (OrganogramaAccess, a mesma guarda que o
// OrganogramaController aplica), para nunca levar a um 404.
export default function OrganizationalChartCard({ ...props }) {
    const allowed = useRouteAccess("organograma");

    if (!allowed) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={OrganizationChartIcon}
            title="Organograma"
            onClick={props.onClick || route("organograma.index")}
            {...props}
        />
    );
}
