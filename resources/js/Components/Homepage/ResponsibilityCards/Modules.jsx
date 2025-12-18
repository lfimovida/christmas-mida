import { AcademicHatIcon } from "@/Components/Icons";
import ResponsibilityCard from "@/Components/Homepage/ResponsibilityCard";

export default function ModulesCard({ ...props }) {
    return (
        <ResponsibilityCard 
            title="Módulos" 
            Icon={AcademicHatIcon} 
            onClick={props.onClick || `${route("coming-soon")}?feature=${encodeURIComponent("Módulos")}`}
            {...props} 
        />
    );
}

