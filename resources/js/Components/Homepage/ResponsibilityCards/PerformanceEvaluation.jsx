import { PerformanceEvaluationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function PerformanceEvaluationCard({...props}) {
    return (
        <ResponsibilityCard
            Icon={PerformanceEvaluationIcon}
            title="Avaliação de Performance"
            {...props}
        />
    );
}
