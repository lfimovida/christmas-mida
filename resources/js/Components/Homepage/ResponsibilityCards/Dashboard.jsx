import { DashboardIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function DashboardCard({title,  ...props}) {
    return (
        <ResponsibilityCard
            Icon={DashboardIcon}
            title={title ? title : "Dashboard"}
            onClick={route("dashboard")}
            {...props}
        />
    );
}
