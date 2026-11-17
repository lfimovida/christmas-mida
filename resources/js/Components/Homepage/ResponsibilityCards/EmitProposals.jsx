import { EmitProposalsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function EmitProposalsCard({ ...props }) {
    // Hide the insurance "Emitir Propostas" entry for credit-only users.
    const user = usePage().props?.auth?.user;
    if (user && user.can_access_insurance === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={EmitProposalsIcon}
            tourId="card-emit-proposals"
            title="Emitir Propostas"
            onClick={route("proposal.reset-and-redirect")}
            {...props}
        ></ResponsibilityCard>
    );
}
