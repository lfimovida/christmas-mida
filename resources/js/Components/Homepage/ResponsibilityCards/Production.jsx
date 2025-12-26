import { ProductionIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function ProductionCard({ ...props }) {
    return (
        <ResponsibilityCard
            Icon={ProductionIcon}
            title="Produção"
            onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Produção")}`}
            {...props}
        />
    );
}
