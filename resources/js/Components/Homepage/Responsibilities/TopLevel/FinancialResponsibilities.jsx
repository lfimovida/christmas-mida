import ResponsibilityContainer from "../../ResponsibilityContainer";
import StaffEvaluationCard from "../../ResponsibilityCards/StaffEvaluation";
import DashboardCard from "../../ResponsibilityCards/Dashboard";

export default function FinancialResponsibilities({ isOpen }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            <DashboardCard title={getDashboardTitle()} specificRoute="dashboard.payments" />
            <StaffEvaluationCard />
        </ResponsibilityContainer>
    );
}
