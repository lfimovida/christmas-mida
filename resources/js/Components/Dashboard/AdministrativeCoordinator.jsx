import NavButton from "@/Components/Dashboard/NavButton";
import ChargesNavButton from "@/Components/Dashboard/ChargesNavButton";
import AnalyseDashboard from "./Analyze";
import ProductionDashboard from "./ProductionDashboard";
import LeadsDashboard from "./Leads";
import StaffContracts from "./StaffContracts";

/**
 * Dashboard of the Coordenadora Administrativa (LF-1375, decisions of
 * 20/09/2026). An administrative role with no production of its own, so:
 *
 * - no «Pessoal» tab (and /painel lands on Análise — config lf.role_reference);
 * - «Produção» is the company-wide tab, seguros AND financiamentos
 *   (dashboard.production) — it used to be the Equipa tab, which for someone
 *   with no subordinates was an empty carousel over zeros, seguros first;
 * - «Contratos» counts the company's people by job title, not policies;
 * - no «Emissões na Real Vida» (CEO only) and no «Cobranças» (CEO + Financeira).
 */
export default function AdministrativeCoordinatorDashboard({
    role,
    reference,
    resultados,
}) {
    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <ChargesNavButton active={reference === "charges"} />
                    <NavButton
                        label="Contratos"
                        path="dashboard.contracts"
                        active={reference === "contracts"}
                    />
                    <NavButton
                        label="Leads"
                        path="dashboard.leads"
                        active={reference === "leads"}
                    />
                    <NavButton
                        label="Produção"
                        path="dashboard.production"
                        active={reference === "production"}
                    />
                    <NavButton
                        label="Análise"
                        path="dashboard.analyse"
                        active={reference === "analyse"}
                    />
                </div>
            </div>

            {reference === "analyse" && (
                <AnalyseDashboard resultados={resultados} showEmissions={false} />
            )}
            {reference === "production" && (
                <ProductionDashboard resultados={resultados} />
            )}
            {reference === "leads" && <LeadsDashboard resultados={resultados} />}
            {reference === "contracts" && (
                <StaffContracts resultados={resultados} />
            )}
        </>
    );
}
