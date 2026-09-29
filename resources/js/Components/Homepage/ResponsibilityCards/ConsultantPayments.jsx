import { ConsultantPaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function ConsultantPaymentsCard({ ...props }) {
    // LF-100197 — só a quem o `role:` de payments.consultant deixa entrar.
    if (!useRouteAccess("paymentsConsultant")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={ConsultantPaymentsIcon}
            title={props.title ? props.title : "Pagamentos Consultores"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("payments.consultant")
            }
            {...props}
        />
    );
}
