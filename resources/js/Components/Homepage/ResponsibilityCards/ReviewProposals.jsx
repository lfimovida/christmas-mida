import { ReviewProposals } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ReviewProposalsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={ReviewProposals}
            title="Rever Propostas"
            onClick={route("proposal.review")}
            {...props}
        />
    );
}
