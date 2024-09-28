import ResponsibilityCard from "../ResponsibilityCard";
import { RecruitmentIcon } from "@/Components/Icons";

export default function RecruitmentCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={RecruitmentIcon}
            title="Recrutamento"
            {...props}
        />
    );
}
