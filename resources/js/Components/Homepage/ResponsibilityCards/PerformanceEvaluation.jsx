import { PerformanceEvaluationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PerformanceEvaluationCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={PerformanceEvaluationIcon}
            onClick={
                props.specificRoute
                    ? route(props.specificRoute)
                    : route("performance.analysis-personal")
            }
            title="Avaliação de Performance"
            {...props}
        />
    );
}
