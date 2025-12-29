import { ExpensesIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ExpensesDashboardCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={ExpensesIcon}
            title={props.title ? props.title : "Dashboard Despesas"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("dashboard.expenses")
            }
            {...props}
        />
    );
}





