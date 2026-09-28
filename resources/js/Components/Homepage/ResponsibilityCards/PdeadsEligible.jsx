import { AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function PdeadsEligibleCard({ ...props }) {
    // LF-100338 — só a quem o `role:` de pdeads.eligible deixa entrar (Coordenador, CN e SuperAdmin eram mandados para a página inicial).
    if (!useRouteAccess("pdeadsEligible")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={AcademicHatIcon}
            onClick={route("pdeads.eligible")}
            title="Elegíveis PDEADS"
            {...props}
        />
    );
}
