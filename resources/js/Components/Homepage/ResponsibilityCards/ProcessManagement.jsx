import { CreditCardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function ProcessManagementCard({ ...props }) {
    // LF-100338 — só a quem ProcessManagementAccess deixa entrar (o SuperAdmin levava 404).
    if (!useRouteAccess("processes")) {
        return null;
    }

    return <ResponsibilityCard tourId="card-processes" Icon={CreditCardIcon} title="Processos de Crédito" onClick={route("processes")} {...props} />;
}
