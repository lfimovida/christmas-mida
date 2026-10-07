import NavButton from "@/Components/Dashboard/NavButton";
import ChargesNavButton from "@/Components/Dashboard/ChargesNavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";
import LeadsDashboard from "@/Components/Dashboard/Leads";
import CollectionsPanel from "@/Components/Dashboard/CollectionsPanel";
import CreditPanel from "@/Components/Dashboard/CreditPanel";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";
import AnalyseDashboard from "@/Components/Dashboard/Analyze";

/**
 * Os separadores do dashboard do Diretor de Operações, pela ordem em que se
 * desenham. Exportado para o teste de JS e para quem mexer em
 * DashboardAccess::ROUTE_ROLES: cada rota daqui tem de deixar entrar o papel
 * (DashboardOperationsDirectorTest compara as duas listas).
 */
export const OPERATIONS_DIRECTOR_TABS = [
    { label: "C's", path: "dashboard.cs", reference: "cs" },
    { label: "DE's", path: "dashboard.des", reference: "des" },
    { label: "DDJ's", path: "dashboard.ddjs", reference: "ddjs" },
    { label: "Pessoal", path: "dashboard", reference: "people" },
    { label: "Leads", path: "dashboard.leads", reference: "leads" },
    { label: "Cobranças", path: "dashboard.charges", reference: "charges" },
    { label: "Crédito", path: "dashboard.credit", reference: "credit" },
    { label: "Produção", path: "dashboard.production", reference: "production" },
    { label: "Análise", path: "dashboard.analyse", reference: "analyse" },
];

/**
 * O dashboard do Diretor de Operações (LF-1380). Até aqui o papel caía no
 * dashboard de Consultor.
 *
 * Composto dos painéis que já existem, como o do Coordenador Nacional
 * (LF-1374): Pessoal é a produção PRÓPRIA (o mesmo separador e os mesmos ⓘ do
 * consultor, LF-1390); C's / DE's / DDJ's são a hierarquia de produção; e os
 * separadores de empresa — Leads, Cobranças, Crédito, Produção, Análise.
 *
 * O ÂMBITO é a definição «âmbito de visibilidade por cargo» (Definições
 * Gerais, VisibilityScope), por omissão `rede_inteira`: com ela os
 * separadores de estrutura, Leads, Crédito, Produção e Análise são a rede
 * inteira da L&F; com `propria_estrutura` são a estrutura do Diretor de
 * Operações (ele e quem está abaixo dele por supervisor_id). As Cobranças são
 * SEMPRE a estrutura, o mesmo âmbito das Apólices em Risco para onde os
 * cartões levam (AtRiskPolicyService::scopeFor). O servidor decide e cada separador di-lo: os de estrutura
 * pelo cabeçalho do carrossel («Rede L&F» / «Equipa»), Leads e Cobranças pelo
 * `scope_label`, Crédito, Produção e Análise pelo `scope` dos ⓘ.
 *
 * Fora, de propósito: Contratos (os cartões abrem /painel/consulta-contratos,
 * que é só do CEO e da Coordenadora Administrativa, e o bloco «Emissões na
 * Real Vida» é só do CEO — decisão 5 de 20/09), Equipa, Carteiras, Pagamentos,
 * Despesas e Total (da Direção Financeira). A Análise também vai sem as
 * Emissões, pela mesma decisão.
 */
export default function OperationsDirectorDashboard({
    role,
    reference,
    resultados,
}) {
    const isStructureTab = ["cs", "des", "ddjs"].includes(reference);

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    {OPERATIONS_DIRECTOR_TABS.map((tab) =>
                        // Cobranças passa pelo ChargesNavButton (LF-1376): some
                        // a uma conta só de crédito, a quem charges() dá 404.
                        tab.reference === "charges" ? (
                            <ChargesNavButton
                                key={tab.reference}
                                label={tab.label}
                                active={reference === tab.reference}
                            />
                        ) : (
                            <NavButton
                                key={tab.reference}
                                label={tab.label}
                                path={tab.path}
                                active={reference === tab.reference}
                            />
                        ),
                    )}
                </div>
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {isStructureTab && <TeamDashboard resultados={resultados} />}
            {reference === "leads" && <LeadsDashboard resultados={resultados} />}
            {reference === "charges" && <CollectionsPanel resultados={resultados} />}
            {reference === "credit" && <CreditPanel resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
            {reference === "analyse" && (
                <AnalyseDashboard resultados={resultados} showEmissions={false} />
            )}
        </>
    );
}
