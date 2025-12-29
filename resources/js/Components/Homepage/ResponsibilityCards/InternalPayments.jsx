import { InternalPaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function InternalPaymentsCard({ ...props }) {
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





