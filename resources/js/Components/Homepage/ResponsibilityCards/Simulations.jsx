import { ViewSimulationsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function SimulationsCard({ ...props }) {
    return (
        <ResponsibilityCard 
            Icon={ViewSimulationsIcon} 
            title="Ver Simulações" 
            onClick={route("simulations.index")}
            {...props} 
        />
    );
}



