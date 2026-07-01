import { ViewSimulationsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function SimulationsCard({ ...props }) {
    // Hide the insurance simulations list for credit-only users (defaults to true).
    const user = usePage().props?.auth?.user;
    if (user && user.can_access_insurance === false) {
        return null;
    }

    return (
        <ResponsibilityCard 
            Icon={ViewSimulationsIcon} 
            title="Ver Simulações" 
            onClick={route("simulations.index")}
            {...props} 
        />
    );
}



