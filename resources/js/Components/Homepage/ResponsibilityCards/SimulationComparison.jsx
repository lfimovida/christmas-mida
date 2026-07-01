import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function SimulationComparisonCard({ ...props }) {
    // Hide the insurance simulation-comparison card for credit-only users.
    const user = usePage().props?.auth?.user;
    if (user && user.can_access_insurance === false) {
        return null;
    }

    const getTitle = () => (
        <>
            Comparação<br></br>de Simulações
        </>
    );
    return (
        <ResponsibilityCard Icon={SimulationIcon} title={getTitle()} {...props} />
    );
}
