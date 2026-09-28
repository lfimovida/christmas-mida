import { FiRefreshCw } from "react-icons/fi";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function SincronizacaoRVSCard({ ...props }) {
    // LF-100338 — só a quem o `role:` de rvs.sync deixa entrar (o SuperAdmin era mandado para a página inicial).
    if (!useRouteAccess("rvsSync")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={FiRefreshCw}
            onClick={route("rvs.sync")}
            title={props.title ? props.title : "Sincronização RVS"}
            {...props}
        />
    );
}
