import { CommissionsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CEODebugCommissionsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={CommissionsIcon}
            title={props.title ? props.title : "Debug Comissões"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("commissions.ceo-debug")
            }
            {...props}
        />
    );
}
