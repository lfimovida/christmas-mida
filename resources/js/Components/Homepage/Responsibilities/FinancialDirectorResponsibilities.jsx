import ResponsibilityContainer from "../ResponsibilityContainer";
import DashboardCard from "../ResponsibilityCards/Dashboard";
import DocumentsCard from "../ResponsibilityCards/Documents";
import CalendarCard from "../ResponsibilityCards/Calendar";
import PaymentsCard from "../ResponsibilityCards/Payments";
import VouchersAndAwardsCard from "../ResponsibilityCards/VouchersAndAwards";
import StaffEvaluationCard from "../ResponsibilityCards/StaffEvaluation";
import WalletsCard from "../ResponsibilityCards/Wallets";
import InvoiceReceiptAcademyCard from "../ResponsibilityCards/InvoiceReceiptAcademy";
import GenerateCommissionsCard from "../ResponsibilityCards/GenerateCommissions";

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
        <div className="flex flex-col space-y-8">
            <ResponsibilityContainer isOpen>
                <DashboardCard
                    title={getExpensesDashboardTitle()}
                    invertColors
                    specificRoute="dashboard.expenses"
                />
                <DashboardCard
                    title={getPaymentsDashboardTitle()}
                    invertColors
                    specificRoute="dashboard.payments"

                />
                <PaymentsCard
                    title={getConsultantPaymentsTitle()}
                    invertColors
                    specificRoute="payments.consultant"
                />
                <PaymentsCard title={getStaffPaymentsTitle()} invertColors specificRoute="payments.internal" />
                <DocumentsCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <InvoiceReceiptAcademyCard invertColors />
                <StaffEvaluationCard invertColors />
                <VouchersAndAwardsCard invertColors />
                <CalendarCard invertColors />
                <WalletsCard invertColors />
            </ResponsibilityContainer>

            <ResponsibilityContainer isOpen>
                <GenerateCommissionsCard invertColors />
            </ResponsibilityContainer>
        </div>
    );
}
