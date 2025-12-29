import { PaymentsDashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PaymentsDashboardCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PaymentsDashboardIcon}
            title={props.title ? props.title : "Dashboard Pagamentos"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("dashboard.payments")
            }
            {...props}
        />
    );
}





