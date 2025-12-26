import ResponsibilityContainer from "../../ResponsibilityContainer";
import StaffEvaluationCard from "../../ResponsibilityCards/StaffEvaluation";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import InternalPaymentsCard from "../../ResponsibilityCards/InternalPayments";
import { isGodMode } from "@/Utils/featureFlags";

export default function FinancialResponsibilities({ isOpen, userRole }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );
    
    // Hide InternalPayments for Coordinator and NationalCoordinator
    const shouldShowInternalPayments = userRole !== 'Coordinator' && userRole !== 'NationalCoordinator';
    
    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {isGodMode() && <DashboardCard title={getDashboardTitle()} specificRoute="dashboard.payments" />}
            {isGodMode() && <StaffEvaluationCard />}
            {shouldShowInternalPayments && <InternalPaymentsCard />}
        </ResponsibilityContainer>
    );
}
