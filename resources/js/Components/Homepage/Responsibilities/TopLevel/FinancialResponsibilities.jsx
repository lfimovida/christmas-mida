import ResponsibilityContainer from "../../ResponsibilityContainer";
import StaffEvaluationCard from "../../ResponsibilityCards/StaffEvaluation";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import InternalPaymentsCard from "../../ResponsibilityCards/InternalPayments";
import CEODebugCommissionsCard from "../../ResponsibilityCards/CEODebugCommissions";
import { isGodMode } from "@/Utils/featureFlags";

export default function FinancialResponsibilities({ isOpen, userRole }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );
    
    // Hide InternalPayments for Coordinator and NationalCoordinator
    const shouldShowInternalPayments = userRole !== 'Coordinator' && userRole !== 'NationalCoordinator';
    
    // Show CEO Debug Commissions for CEO and Financial Director roles
    const shouldShowCEODebug = userRole === 'CEO' || userRole === 'FinancialDirector';

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {isGodMode() && <DashboardCard title={getDashboardTitle()} specificRoute="dashboard.payments" />}
            {isGodMode() && <StaffEvaluationCard />}
            {shouldShowInternalPayments && <InternalPaymentsCard />}
            {shouldShowCEODebug && (
                <CEODebugCommissionsCard
                    title="Validação das comissões - TESTE"
                    specificRoute="commissions.test"
                />
            )}
        </ResponsibilityContainer>
    );
}
