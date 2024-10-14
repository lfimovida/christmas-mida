import { SimulationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function SimulationComparisonCard({ ...props }) {
    const getTitle = () => (
        <>
            Comparação<br></br>de Simulações
        </>
    );
    return (
        <ResponsibilityCard Icon={SimulationIcon} title={getTitle()} {...props} />
    );
}
