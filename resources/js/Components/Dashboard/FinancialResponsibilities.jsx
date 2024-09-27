import ResponsibilityContainer from "./ResponsibilityContainer";
import ResponsibilitiesCard from "./ResponsibilitiesCard";
import { DashboardIcon, EvaluationIcon } from "@/Components/Icons";

export default function FinancialResponsibilities({ isOpen }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );
    const getEvaluationTitle = () => (
        <>
            Avaliação<br></br>dos Internos
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <ResponsibilitiesCard
                Icon={DashboardIcon}
                title={getDashboardTitle()}
            ></ResponsibilitiesCard>
            <ResponsibilitiesCard
                Icon={EvaluationIcon}
                title={getEvaluationTitle()}
            ></ResponsibilitiesCard>
        </ResponsibilityContainer>
    );
}
