import ResponsibilityCard from "../ResponsibilityCard";
import { RecruitmentIcon } from "@/Components/Icons";

export default function RecruitmentCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={RecruitmentIcon}
            title="Recrutamento"
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Recrutamento")}`}
            {...props}
        />
    );
}
