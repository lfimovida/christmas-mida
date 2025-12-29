import { CommissionsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CommissionsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={CommissionsIcon}
            title={props.title ? props.title : "Comissões"}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("commissions.financial")
            }
            {...props}
        />
    );
}





