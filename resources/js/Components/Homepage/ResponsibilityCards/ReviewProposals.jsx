import { ReviewProposals } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";
import { usePage } from "@inertiajs/react";

export default function ReviewProposalsCard({ ...props }) {
    // Hide the insurance "Rever Propostas" entry for credit-only users
    // (can_access_insurance defaults to true, so this only affects accounts
    // explicitly flagged credit-only, e.g. under a Gestor(a) de Crédito).
    const user = usePage().props?.auth?.user;
    if (user && user.can_access_insurance === false) {
        return null;
    }

    return (
        <ResponsibilityCard
            Icon={ReviewProposals}
            title={props.title ? props.title : "Rever Propostas"}
            onClick={route("proposal.review")}
            {...props}
        />
    );
}
