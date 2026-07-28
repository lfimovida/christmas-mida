import { EmitProposalsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

// Shortcut straight into the funding wizard, for the credit roles (LF-148).
// It skips the sector chooser entirely.
//
// Deliberately unguarded: the Super Gestor(a) carries no EmitProposals card at
// all, so hiding this one would leave her homepage with no way into the wizard.
// The Gestor(a) de Crédito does carry both, so SHE gates this card at the call
// site (CreditTeamManagerResponsibilities) to avoid two entries doing the same
// thing. Keep that decision there, not here.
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
