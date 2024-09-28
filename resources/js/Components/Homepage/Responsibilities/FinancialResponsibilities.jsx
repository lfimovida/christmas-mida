import ResponsibilityContainer from "../ResponsibilityContainer";
import InternsEvaluationCard from "../ResponsibilityCards/InternsEvaluation";
import DashboardCard from "../ResponsibilityCards/Dashboard";

export default function FinancialResponsibilities({ isOpen }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DashboardCard title={getDashboardTitle()} />
            <InternsEvaluationCard />
        </ResponsibilityContainer>
    );
}
