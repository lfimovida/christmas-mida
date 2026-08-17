import NavButton from "@/Components/Dashboard/NavButton";
import TeamDashboard from "@/Components/Dashboard/Team";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import PaymentsDashboard from "@/Components/Dashboard/Payments";
import ExpensesDashboard from "@/Components/Dashboard/ExpensesDashboard";
import TotalDashboard from "@/Components/Dashboard/TotalDashboard";
import ContractsDirectorFinancal from "@/Components/Dashboard/ContractsDirectorFinancal";
import AnalyseDashboard from "@/Components/Dashboard/Analyze";
import LeadsDashboard from "@/Components/Dashboard/Leads";
import ContractsDashboard from "@/Components/Dashboard/Contracts";
import CollectionsPanel from "@/Components/Dashboard/CollectionsPanel";
import MarketingDashboard from "@/Components/Dashboard/MarketingDashboard";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";
import CreditPanel from "@/Components/Dashboard/CreditPanel";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";

export default function CEODashboard({ role, reference, resultados }) {
    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
                    <NavButton label="Equipa" path="dashboard.team" active={reference === 'team'} />
                    <NavButton label="Análise" path="dashboard.analyse" active={reference === 'analyse'} />
                    <NavButton label="Leads" path="dashboard.leads" active={reference === 'leads'} />
                    <NavButton label="Contratos" path="dashboard.contracts" active={reference === 'contracts'} />
                    <NavButton label="Cobranças" path="dashboard.charges" active={reference === 'charges'} />
                    <NavButton label="Pagamentos" path="dashboard.payments" active={reference === 'payments'} />
                    <NavButton label="Despesas" path="dashboard.expenses" active={reference === 'expenses'} />
                    <NavButton label="Total" path="dashboard.total" active={reference === 'total'} />
                    <NavButton label="C's" path="dashboard.cs" active={reference === 'cs'} />
                    <NavButton label="DE's" path="dashboard.des" active={reference === 'des'} />
                    <NavButton label="DDJ's" path="dashboard.ddjs" active={reference === 'ddjs'} />
                    <NavButton label="Carteiras" path="dashboard.wallets" params={{ mode: 'god' }} active={reference === 'wallets'} />
                    <NavButton label="Crédito" path="dashboard.credit" active={reference === 'credit'} />
                    <NavButton label="Produção" path="dashboard.production" active={reference === 'production'} />
                </div>
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "team" && <TeamDashboard resultados={resultados} />}
            {reference === "analyse" && <AnalyseDashboard resultados={resultados} />}
            {reference === "leads" && <LeadsDashboard resultados={resultados} />}
            {reference === "contracts" && <ContractsDashboard resultados={resultados} />}
            {reference === "charges" && <CollectionsPanel resultados={resultados} />}
            {reference === "payments" && <PaymentsDashboard resultados={resultados} />}
            {reference === "expenses" && <ExpensesDashboard resultados={resultados} />}
            {reference === "total" && <TotalDashboard resultados={resultados} />}
            {reference === "cs" && <TeamDashboard resultados={resultados} />}
            {reference === "des" && <TeamDashboard resultados={resultados} />}
            {reference === "ddjs" && <TeamDashboard resultados={resultados} />}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference === "credit" && <CreditPanel resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
        </>
    );
}

