import { FaCoins } from "react-icons/fa";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function GenerateCommissionsCard({...props}) {
    // LF-100338 — só a quem o `role:` de commissions.generate deixa entrar (o SuperAdmin era mandado para a página inicial).
    if (!useRouteAccess("generateCommissions")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={FaCoins}
            onClick={route("commissions.generate")}
            title="Gerar comissões"
            {...props}
        />
    );
}
