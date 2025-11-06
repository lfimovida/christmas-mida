import { EvaluationsIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function EvaluationAnalysisCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={EvaluationsIcon}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("performance.analysis.personal")
            }
            title="Análise de Avaliações"
            {...props}
        />
    );
}
