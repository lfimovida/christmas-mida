import { EmitProposalsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EmitProposalsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={EmitProposalsIcon}
            title="Emitir Propostas"
            onClick={route("proposals.business-sector")}
            {...props}
        ></ResponsibilityCard>
    );
}
