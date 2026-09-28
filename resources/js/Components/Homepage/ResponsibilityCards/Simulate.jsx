import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// LF-100246 — the single simulation entry on every homepage: it always opens
// the Simuladores page, which holds the insurance simulators AND the credit
// simulator (there is no separate credit card any more). The Real Vida agent
// portal the button used to redirect to is now a fallback link on that page.
// Credit-only users get the card too: the page shows them only the credit
// section.
export default function SimulateCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={SimulationIcon}
            title="Simular"
            onClick={route("simulate")}
            {...props}
        />
    );
}
