import { ContractsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ContractsCard({ ...props }) {
    return (
        <ResponsibilityCard 
            Icon={ContractsIcon} 
            title="Contratos" 
            onClick={props.onClick || route("dashboard.contracts")}
            {...props} 
        />
    );
}
