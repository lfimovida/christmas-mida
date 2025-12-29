import { ConsultantPaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ConsultantPaymentsCard({ ...props }) {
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





