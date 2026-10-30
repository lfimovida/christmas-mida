import ResponsibilityCard from "../ResponsibilityCard";
import { FaMagic } from "react-icons/fa";
import { useRouteAccess } from "@/Utils/routeAccess";

// LF-1558 — Marketing → Estúdio. Só se desenha quando a rota deixa entrar
// (MarketingStudioAccess: flag + Configurações Gerais).
export default function MarketingStudioCard(props) {
    const allowed = useRouteAccess("marketingStudio");
    if (!allowed) return null;

    return (
        <ResponsibilityCard
            Icon={FaMagic}
            title="Estúdio"
            onClick={route("marketing-studio.index")}
            {...props}
        />
    );
}
