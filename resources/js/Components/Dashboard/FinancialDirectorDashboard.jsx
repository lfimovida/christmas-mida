import NavButton from "@/Components/Dashboard/NavButton";
import { useForm, usePage } from "@inertiajs/react";
import { useEffect } from "react";
import { useFeatures } from "@/Components/Hooks/useFeatures";
import PaymentsDashboard from "@/Components/Dashboard/Payments";
import ExpensesDashboard from "@/Components/Dashboard/ExpensesDashboard";
import TotalDashboard from "@/Components/Dashboard/TotalDashboard";
import ContractsDirectorFinancal from "@/Components/Dashboard/ContractsDirectorFinancal";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";
import CollectionsPanel from "@/Components/Dashboard/CollectionsPanel";
import FinancialClose from "@/Components/Dashboard/FinancialClose";

/**
 * Painel da Diretora Financeira.
 *
 * Duas configurações, decididas por `Features::experimental()` (LF-100260):
 *
 * - **flag desligada** (produção) — os separadores de hoje, Contratos · Total ·
 *   Despesas · Pagamentos · Carteiras · Produção, agora com um ⓘ em cada
 *   número a dizer o que ele conta (LF-1376/LF-1390), mais **Cobranças**.
 *   Cobranças não é proposta nossa: é a decisão da reunião de 20/09 («as
 *   cobranças/pagamentos são do CEO e da Financeira»), a rota já existia e o
 *   papel já via a empresa toda (CHARGES_COMPANY_WIDE_ROLES) — só faltava o
 *   botão. A mesma decisão tira-as à Coordenadora Administrativa no PR #341.
 *
 * - **flag ligada** (dev) — a PROPOSTA: os separadores passam a ser o trabalho
 *   dela, por ordem de execução. **Fecho do mês** (escriturados por marcar →
 *   comissões geradas → recibos → pagas → salários internos → dívida de
 *   cancelados), **Cobranças**, **Carteiras** e **Produção**. Contratos, Total,
 *   Despesas e Pagamentos saem — ver docs/dashboards/financeira.md para o
 *   porquê de cada um, número a número.
 *
 * «Emissões na Real Vida» não aparece em nenhuma das duas: é do CEO (decisão
 * de 20/09) e este painel nunca a teve (vive em Analyze.jsx e Contracts.jsx).
 */
export default function FinancialDirectorDashboard({ role, reference, resultados }) {
    const { experimental } = useFeatures();
    const { get } = useForm();

    // charges() faz `abort_unless($user->can_access_insurance, 404)`: a
    // cobrança é dado de seguros, por isso uma conta só de crédito não lá
    // chega. Sem esta guarda o botão levava-a a um 404 — o defeito que o
    // LF-1390 já tinha corrigido nos atalhos dos cartões (um link que aterra
    // num erro lê-se como a página estar avariada).
    const canSeeCharges = usePage().props?.auth?.user?.can_access_insurance !== false;

    useEffect(() => {
        if (reference === "people") {
            // A landing de config('lf.role_reference') é «payments»; com a
            // proposta ligada o controlador já redireciona para o Fecho do mês.
            // (Por route(), não por um caminho escrito à mão: o original
            // apontava para /dashboard/payments, que não é rota nenhuma — as
            // rotas do painel vivem sob /painel. Nunca se notou porque o
            // controlador nunca deixa a Financeira chegar aqui com «people».)
            return get(route(experimental ? "dashboard.close" : "dashboard.payments"));
        }
    }, [reference, experimental]);

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    {experimental ? (
                        <NavButton label="Fecho do mês" path="dashboard.close" active={reference === 'close'} />
                    ) : (
                        <>
                            <NavButton label="Contratos" path="dashboard.contracts" active={reference === 'contracts'} />
                            <NavButton label="Total" path="dashboard.total" active={reference === 'total'} />
                            <NavButton label="Despesas" path="dashboard.expenses" active={reference === 'expenses'} />
                            <NavButton label="Pagamentos" path="dashboard.payments" active={reference === 'payments'} />
                        </>
                    )}
                    {canSeeCharges && (
                        <NavButton label="Cobranças" path="dashboard.charges" active={reference === 'charges'} />
                    )}
                    <NavButton label="Carteiras" path="dashboard.wallets" params={{ mode: 'god' }} active={reference === 'wallets'} />
                    <NavButton label="Produção" path="dashboard.production" active={reference === 'production'} />
                </div>
            </div>

            {reference === "close" && <FinancialClose resultados={resultados} />}
            {reference === "charges" && <CollectionsPanel resultados={resultados} />}
            {reference === "payments" && <PaymentsDashboard resultados={resultados} />}
            {reference === "expenses" && <ExpensesDashboard resultados={resultados} />}
            {reference === "total" && <TotalDashboard resultados={resultados} />}
            {reference === "contracts" && <ContractsDirectorFinancal resultados={resultados} />}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
        </>
    );
}
