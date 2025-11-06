import { SearchIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function AnalisePerfromanceCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={SearchIcon}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("performance.analysis.personal")
            }
            title="Análise de Performance"
            {...props}
        />
    );
}
