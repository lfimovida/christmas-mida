import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function LeadsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            title="Leads"
            {...props}
        />
    );
}
