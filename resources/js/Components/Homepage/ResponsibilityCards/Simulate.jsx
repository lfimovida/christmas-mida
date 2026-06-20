import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function SimulateCard({ forceInternal = false, ...props }) {
    const { homepageSimulateUrlNormal, auth } = usePage().props;

    // Hide the insurance simulator for credit-only users (defaults to true, so this
    // only affects accounts explicitly flagged credit-only, e.g. under a Gestor(a)
    // de Crédito). Mirrors the server-side insurance.access route guard.
    if (auth?.user && auth.user.can_access_insurance === false) {
        return null;
    }

    // Check if user is a Trainee (Formando) - mock mode is always enabled for them
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;

    // In mock mode or if forceInternal is true, always use internal route
    if (isMockMode || forceInternal) {
        return (
            <ResponsibilityCard
                Icon={SimulationIcon}
                title="Simular"
                onClick={route('simulate')}
                {...props}
            />
        );
    }

    const simulateUrl = homepageSimulateUrlNormal || 'simulate';

    // Check if it's an external URL (starts with http:// or https://)
    const isExternalUrl = simulateUrl.startsWith('http://') || simulateUrl.startsWith('https://');

    // Compute the final URL - either external URL or route URL
    const finalUrl = isExternalUrl ? simulateUrl : route(simulateUrl);

    return (
        <ResponsibilityCard
            Icon={SimulationIcon}
            title="Simular"
            onClick={finalUrl}
            {...props}
        />
    );
}
