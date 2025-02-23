import { SearchIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function AnalisePerfromanceCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={SearchIcon}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("analise.performance")
            }
            title="Análise de Performance"
            {...props}
        />
    );
}
