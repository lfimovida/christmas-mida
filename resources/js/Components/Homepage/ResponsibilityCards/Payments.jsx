import { PaymentsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PaymentsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PaymentsIcon}
            title="Pagamentos"
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("dashboard.payments")
            }
            {...props}
        />
    );
}
