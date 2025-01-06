import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DashboardCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title={props.title ? props.title : "Dashboard"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("dashboard")
            }
            {...props}
        />
    );
}
