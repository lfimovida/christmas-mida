import NavButton from "@/Components/Dashboard/NavButton";
import { useForm } from "@inertiajs/react";
import { use, useEffect } from "react";
import PaymentsDashboard from "@/Components/Dashboard/Payments";
import ExpensesDashboard from "@/Components/Dashboard/ExpensesDashboard";
import TotalDashboard from "@/Components/Dashboard/TotalDashboard";
import ContractsDirectorFinancal from "@/Components/Dashboard/ContractsDirectorFinancal";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";

export default function FinancialDirectorDashboard({ role, reference, resultados }) {

    const { get } = useForm();

    useEffect(() => {
        if (reference === 'people') {
            return get('/dashboard/payments');
        }
    }, [reference])

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Contratos" path="dashboard.contracts" active={reference === 'contracts'} />
                    <NavButton label="Total" path="dashboard.total" active={reference === 'total'} />
                    <NavButton label="Despesas" path="dashboard.expenses" active={reference === 'expenses'} />
                    <NavButton label="Pagamentos" path="dashboard.payments" active={reference === 'payments'} />
                    <NavButton label="Carteiras" path="dashboard.wallets" params={{ mode: 'god' }} active={reference === 'wallets'} />
                    <NavButton label="Produção" path="dashboard.production" active={reference === 'production'} />
                </div>
            </div>

            {reference === "payments" && <PaymentsDashboard resultados={resultados} />}
            {reference === "expenses" && <ExpensesDashboard resultados={resultados} />}
            {reference === "total" && <TotalDashboard resultados={resultados} />}
            {reference === "contracts" && <ContractsDirectorFinancal resultados={resultados} />}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
        </>
    );
}
