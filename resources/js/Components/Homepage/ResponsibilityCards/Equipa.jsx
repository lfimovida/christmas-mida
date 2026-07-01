import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EquipaCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={PersonIcon}
            title="Equipa"
            onClick={route("staff")}
            {...props}
        />
    );
}
