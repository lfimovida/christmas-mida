import { EmitProposalsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// Shortcut straight into the funding wizard, for the credit roles (LF-148).
// Unlike EmitProposals, this one has no can_access_insurance guard: it skips the
// sector chooser entirely, so it is relevant precisely to the credit-only users
// that the insurance shortcut hides itself from.
export default function EmitFundingCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={EmitProposalsIcon}
            title="Emitir Financiamento"
            onClick={route("proposal.start-funding")}
            {...props}
        ></ResponsibilityCard>
    );
}
