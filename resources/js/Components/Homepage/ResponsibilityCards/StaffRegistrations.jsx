import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function StaffRegistrationsCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PersonIcon}
            title="Registos Internos"
            onClick={route("staff")}
            {...props}
        />
    );
}
