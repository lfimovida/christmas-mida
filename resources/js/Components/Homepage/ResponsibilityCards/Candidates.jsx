import { CandidatesIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CandidatesCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={CandidatesIcon}
            title="Candidatos"
            {...props}
        />
    );
}
