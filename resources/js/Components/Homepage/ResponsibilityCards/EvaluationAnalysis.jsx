import { EvaluationsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EvaluationAnalysisCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={EvaluationsIcon}
            title="Análise de Avaliações"
            {...props}
        />
    );
}
