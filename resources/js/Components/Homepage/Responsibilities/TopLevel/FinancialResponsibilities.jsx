import ResponsibilityContainer from "../../ResponsibilityContainer";
import StaffEvaluationCard from "../../ResponsibilityCards/StaffEvaluation";
import DashboardCard from "../../ResponsibilityCards/Dashboard";
import InternalPaymentsCard from "../../ResponsibilityCards/InternalPayments";
import CEODebugCommissionsCard from "../../ResponsibilityCards/CEODebugCommissions";
import ExpensesDashboardCard from "../../ResponsibilityCards/ExpensesDashboard";
import CommissionsCard from "../../ResponsibilityCards/Commissions";
import ConsultantPaymentsCard from "../../ResponsibilityCards/ConsultantPayments";
import GenerateCommissionsCard from "../../ResponsibilityCards/GenerateCommissions";
import CommissionSettingsCard from "../../ResponsibilityCards/CommissionSettings";
import PdeadsEligibleCard from "../../ResponsibilityCards/PdeadsEligible";
import WalletsCard from "../../ResponsibilityCards/Wallets";
import SincronizacaoRVSCard from "../../ResponsibilityCards/SincronizacaoRVS";
import ClientAnniversariesCard from "../../ResponsibilityCards/ClientAnniversaries";
import PoliciesAtRiskCard from "../../ResponsibilityCards/PoliciesAtRisk";
import NationalRankingCard from "../../ResponsibilityCards/NationalRanking";
import AccountingCard from "../../ResponsibilityCards/Accounting";

export default function FinancialResponsibilities({ isOpen, userRole }) {
    const getDashboardTitle = () => (
        <>
            Dashboard<br></br>Financeira
        </>
    );

    // CEO has the full financial toolset (same functionalities as the Financial Director).
    if (userRole === 'CEO') {
        return (
            <ResponsibilityContainer isOpen={isOpen}>
                <DashboardCard title={getDashboardTitle()} specificRoute="dashboard.payments" />
                <ExpensesDashboardCard
                    title={<>Dashboard<br></br>Despesas</>}
                    specificRoute="dashboard.expenses"
                />
                <CommissionsCard title="Comissões" specificRoute="commissions.financial" />
                <DashboardCard
                    title="Financiamentos Escriturados"
                    specificRoute="financial.escriturados"
                    accessKey="financialEscriturados"
                />
                <ConsultantPaymentsCard
                    title={<>Pagamentos<br></br>Consultores</>}
                    specificRoute="payments.consultant"
                />
                <InternalPaymentsCard
                    title={<>Pagamentos<br></br>Internos</>}
                    specificRoute="payments.internal"
                />
                {/* LF-1656 — guarda-se sozinho (routeAccess.accounting). */}
                <AccountingCard />
                <GenerateCommissionsCard />
                <SincronizacaoRVSCard />
                <NationalRankingCard />
            <ClientAnniversariesCard />
                <PoliciesAtRiskCard />
                <CommissionSettingsCard />
                <PdeadsEligibleCard />
                <WalletsCard specificRoute="dashboard.wallets" />
                <StaffEvaluationCard />
                {/* "Validação das comissões - TESTE" hidden for the CEO now that the
                    operational Comissões page is available. The route (commissions.test)
                    stays active and reachable by URL for internal validation. */}
            </ResponsibilityContainer>
        );
    }

    // Hide InternalPayments for Coordinator and NationalCoordinator
    const shouldShowInternalPayments = userRole !== 'Coordinator' && userRole !== 'NationalCoordinator';

    // Show CEO Debug Commissions for CEO and Financial Director roles
    const shouldShowCEODebug = userRole === 'CEO' || userRole === 'FinancialDirector';

    return (
        <ResponsibilityContainer isOpen={isOpen}>
            {<DashboardCard title={getDashboardTitle()} specificRoute="dashboard.payments" />}
            {<SincronizacaoRVSCard />}
            <ClientAnniversariesCard />
            <PoliciesAtRiskCard />
            {<StaffEvaluationCard />}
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
