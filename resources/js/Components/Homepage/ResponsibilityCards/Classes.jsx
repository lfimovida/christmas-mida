import { PersonIcon } from "@/Components/Icons";
import ResponsibilityCard from "@/Components/Homepage/ResponsibilityCard";

export default function ClassesCard({ ...props }) {
    return (
        <ResponsibilityCard 
            title="Turmas" 
            Icon={PersonIcon} 
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Turmas")}`}
            {...props} 
        />
    );
}
