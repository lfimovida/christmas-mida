import { InternalPaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { useRouteAccess } from "@/Utils/routeAccess";

export default function InternalPaymentsCard({ ...props }) {
    // LF-100197 — só a quem o `role:` de payments.internal deixa entrar.
    if (!useRouteAccess("paymentsInternal")) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={InternalPaymentsIcon}
            title={props.title ? props.title : "Pagamentos Internos"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("payments.internal")
            }
            {...props}
        />
    );
}
