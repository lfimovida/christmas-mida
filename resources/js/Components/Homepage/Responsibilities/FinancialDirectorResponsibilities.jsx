import ResponsibilityContainer from "../ResponsibilityContainer";
import ExpensesDashboardCard from "../ResponsibilityCards/ExpensesDashboard";
import PaymentsDashboardCard from "../ResponsibilityCards/PaymentsDashboard";
import CommissionsCard from "../ResponsibilityCards/Commissions";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import ConsultantPaymentsCard from "../ResponsibilityCards/ConsultantPayments";
import InternalPaymentsCard from "../ResponsibilityCards/InternalPayments";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import VouchersAndAwardsCard from "../ResponsibilityCards/VouchersAndAwards";
import VouchersManagementCard from "../ResponsibilityCards/VouchersManagement";
import StaffEvaluationCard from "../ResponsibilityCards/StaffEvaluation";
import WalletsCard from "../ResponsibilityCards/Wallets";
import GenerateCommissionsCard from "../ResponsibilityCards/GenerateCommissions";
import AcademyCandidatesCard from "../ResponsibilityCards/AcademyCandidates";
import { isGodMode } from "@/Utils/featureFlags";

export default function FinancialDirectorResponsibilities() {
    const getExpensesDashboardTitle = () => (
        <>
            Dashboard<br></br>Despesas
        </>
    );

    const getPaymentsDashboardTitle = () => (
        <>
            Dashboard<br></br>Pagamentos
        </>
    );

    const getConsultantPaymentsTitle = () => (
        <>
            Pagamentos<br></br>Consultores
        </>
    );

    const getStaffPaymentsTitle = () => (
        <>
            Pagamentos<br></br>Internos
        </>
    );

    return (
        <ResponsibilityContainer isOpen>
            {isGodMode() && <ExpensesDashboardCard
                title={getExpensesDashboardTitle()}
                invertColors
                specificRoute="dashboard.expenses"
            />}
            {isGodMode() && <PaymentsDashboardCard
                title={getPaymentsDashboardTitle()}
                invertColors
                specificRoute="dashboard.payments"
            />}
            <CommissionsCard
                title="Comissões"
                invertColors
                specificRoute="commissions.financial"
            />
            {isGodMode() && <DashboardCard
                title="Financiamentos Escriturados"
                invertColors
                specificRoute="financial.escriturados"
            />}
            <ConsultantPaymentsCard
                title={getConsultantPaymentsTitle()}
                invertColors
                specificRoute="payments.consultant"
            />
            <InternalPaymentsCard 
                title={getStaffPaymentsTitle()} 
                invertColors 
                specificRoute="payments.internal" 
            />
            <DocumentsCard invertColors />
            <VouchersManagementCard invertColors />
            {isGodMode() && <StaffEvaluationCard invertColors />}
            {isGodMode() && <VouchersAndAwardsCard 
                invertColors 
                onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Vouchers e Prémios")}`}
            />}
            {isGodMode() && <CalendarCard invertColors />}
            {isGodMode() && <WalletsCard 
                invertColors 
                specificRoute="dashboard.wallets"
            />}
            <GenerateCommissionsCard invertColors />
            <AcademyCandidatesCard onClick={route("academy.candidates.index")} invertColors />
        </ResponsibilityContainer>
    );
}
