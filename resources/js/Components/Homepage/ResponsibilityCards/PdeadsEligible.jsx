import { AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PdeadsEligibleCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={AcademicHatIcon}
            onClick={route("pdeads.eligible")}
            title="Elegíveis PDEADS"
            {...props}
        />
    );
}
