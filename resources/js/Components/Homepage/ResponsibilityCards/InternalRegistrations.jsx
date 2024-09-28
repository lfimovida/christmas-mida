import { PeopleIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function InternalRegistrationsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PeopleIcon}
            title="Registos Internos"
            {...props}
        />
    );
}
