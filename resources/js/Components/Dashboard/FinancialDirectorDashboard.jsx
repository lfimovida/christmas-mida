import NavButton from "@/Components/Dashboard/NavButton";
import AnalyseDashboard from "./Analyze";
import { useForm } from "@inertiajs/react";
import TeamDashboard from "./Team";
import LeadsDashboard from "./Leads";
import ContractsDashboard from "./Contracts";
import { use, useEffect } from "react";
import PaymentsDashboard from "./Payments";
import ExpensesDashboard from "./ExpensesDashboard";
import TotalDashboard from "./TotalDashboard";

export default function FinancialDirectorDashboard({ role, reference, resultados }) {

    const { get } = useForm();

    useEffect(() => {
        if (reference === 'people') {
            return get('/dashboard/payments');
        }
    }, [reference])

    return (
        <>
            <div className="flex justify-end">
                <NavButton label="Contratos" path="/dashboard/contracts" active={reference === 'contracts'} />
                <NavButton label="Total" path="/dashboard/total" active={reference === 'total'} />
                <NavButton label="Despesas" path="/dashboard/expenses" active={reference === 'expenses'} />
                <NavButton label="Pagamentos" path="/dashboard/payments" active={reference === 'payments'} />
            </div>

            {reference === "payments" && <PaymentsDashboard resultados={resultados} />}
            {reference === "expenses" && <ExpensesDashboard resultados={resultados} />}
            {reference === "total" && <TotalDashboard resultados={resultados} />}
            {reference === "contracts" && <ContractsDashboard resultados={resultados} />}
        </>
    );
}
