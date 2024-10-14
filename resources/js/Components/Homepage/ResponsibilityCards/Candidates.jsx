import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function CandidatesCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            title="Candidatos"
            {...props}
        />
    );
}
