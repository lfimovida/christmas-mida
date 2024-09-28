import { OrganizationChartIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function OrganizationalChartCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={OrganizationChartIcon}
            title="Organograma"
            {...props}
        />
    );
}
