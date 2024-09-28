import { EvaluationIcon } from "@/Components/Icons";
import ResponsibilityCard from "../ResponsibilityCard";

export default function InternsEvaluationCard({ ...props }) {
    const getEvaluationTitle = () => (
        <>
            Avaliação<br></br>dos Internos
        </>
    );
    return (
        <ResponsibilityCard
            Icon={EvaluationIcon}
            title={getEvaluationTitle()}
            {...props}
        />
    );
}
