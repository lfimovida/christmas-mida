import ResponsibilityContainer from "../ResponsibilityContainer";
import ExpensesDashboardCard from "../ResponsibilityCards/ExpensesDashboard";
import PaymentsDashboardCard from "../ResponsibilityCards/PaymentsDashboard";
import CommissionsCard from "../ResponsibilityCards/Commissions";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import ConsultantPaymentsCard from "../ResponsibilityCards/ConsultantPayments";
import ConsultantContractsCard from "../ResponsibilityCards/ConsultantContracts";
import InternalPaymentsCard from "../ResponsibilityCards/InternalPayments";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import VouchersAndAwardsCard from "../ResponsibilityCards/VouchersAndAwards";
import VouchersManagementCard from "../ResponsibilityCards/VouchersManagement";
import StaffEvaluationCard from "../ResponsibilityCards/StaffEvaluation";
import WalletsCard from "../ResponsibilityCards/Wallets";
import GenerateCommissionsCard from "../ResponsibilityCards/GenerateCommissions";
import CommissionSettingsCard from "../ResponsibilityCards/CommissionSettings";
import ReviewProposalsCard from "../ResponsibilityCards/ReviewProposals";
import RealEstateProcessesCard from "../ResponsibilityCards/RealEstateProcesses";
import PdeadsEligibleCard from "../ResponsibilityCards/PdeadsEligible";
import StaffRegistrationsCard from "../ResponsibilityCards/StaffRegistrations";
import SincronizacaoRVSCard from "../ResponsibilityCards/SincronizacaoRVS";
import PoliciesAtRiskCard from "../ResponsibilityCards/PoliciesAtRisk";
import NationalRankingCard from "../ResponsibilityCards/NationalRanking";
import SimulateCard from "../ResponsibilityCards/Simulate";
import OrganizationalChartCard from "../ResponsibilityCards/OrganizationalChart";
import AccountingCard from "../ResponsibilityCards/Accounting";
import LeadsCard from "../ResponsibilityCards/Leads";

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
            {<ExpensesDashboardCard
                title={getExpensesDashboardTitle()}
                invertColors
                specificRoute="dashboard.expenses"
            />}
            {<PaymentsDashboardCard
                title={getPaymentsDashboardTitle()}
                invertColors
                specificRoute="dashboard.payments"
            />}
            <CommissionsCard
                title="Comissões"
                invertColors
                specificRoute="commissions.financial"
            />
            {<DashboardCard
                title="Financiamentos Escriturados"
                invertColors
                specificRoute="financial.escriturados"
                    accessKey="financialEscriturados"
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
            {/* LF-1653 — guarda-se sozinho (routeAccess.consultantContracts). */}
            <ConsultantContractsCard invertColors />
            {/* LF-1656 — guarda-se sozinho (routeAccess.accounting, flag desligada por omissão). */}
            <AccountingCard invertColors />
            <ReviewProposalsCard invertColors />
            <RealEstateProcessesCard invertColors />
            <NationalRankingCard invertColors />
            {/* LF-1931 (Francisco 17/11 #26) — abre /painel/leads, que já lhe desenha as Leads (LF-1796). */}
            <LeadsCard invertColors />
            <DocumentsCard invertColors />
            <VouchersManagementCard invertColors />
            {<StaffEvaluationCard invertColors />}
            {<VouchersAndAwardsCard 
                invertColors 
                onClick={`${route("coming-soon")}?feature=${encodeURIComponent("Vouchers e Prémios")}`}
            />}
            {<CalendarCard invertColors />}
            {<WalletsCard
                invertColors
                specificRoute="dashboard.wallets"
            />}
            <StaffRegistrationsCard invertColors />
            {/* LF-100195 — guarda-se sozinho (routeAccess.organograma). */}
            <OrganizationalChartCard invertColors />
            <GenerateCommissionsCard invertColors />
            <SincronizacaoRVSCard invertColors />
            <PoliciesAtRiskCard invertColors />
            <CommissionSettingsCard invertColors />
            <PdeadsEligibleCard invertColors />
            <SimulateCard invertColors />
        </ResponsibilityContainer>
    );
}
