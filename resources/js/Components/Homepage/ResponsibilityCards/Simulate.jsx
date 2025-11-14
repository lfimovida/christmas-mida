import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function SimulateCard({ ...props }) {
    return (
        <ResponsibilityCard 
            Icon={SimulationIcon} 
            title="Simular" 
            onClick={props.onClick || route("simulate")}
            {...props} 
        />
    );
}
