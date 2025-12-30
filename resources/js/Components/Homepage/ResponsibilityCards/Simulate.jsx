import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";
import { isGodMode } from "@/Utils/featureFlags";

export default function SimulateCard({ ...props }) {
    const { homepageSimulateUrlNormal, homepageSimulateUrlGod } = usePage().props;
    
    // Determine which URL to use based on god mode
    const simulateUrl = isGodMode() 
        ? (homepageSimulateUrlGod || 'simulate')
        : (homepageSimulateUrlNormal || 'simulate');
    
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
