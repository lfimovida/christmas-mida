import { HouseIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

/** Entrada «Processos de Imobiliário» (LF-1166) — irmã do cartão Processos de Crédito. */
export default function RealEstateProcessesCard({ ...props }) {
    // LF-100338 pattern: drawn only when the route lets this user in, decided
    // on the server by the route's own guard (RealEstateProcessController::canOpen).
    if (!useRouteAccess("realEstateProcesses")) {
        return null;
    }

    return <ResponsibilityCard Icon={HouseIcon} title="Processos de Imobiliário" onClick={route("real-estate.processes")} {...props} />;
}
