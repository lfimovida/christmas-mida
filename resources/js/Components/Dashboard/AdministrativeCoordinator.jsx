import NavButton from "@/Components/Dashboard/NavButton";
import AnalyseDashboard from "./Analyze";
import TeamDashboard from "./Team";
import LeadsDashboard from "./Leads";
import ContractsDashboard from "./Contracts";
import ChargesPanel from "./ChargesPanel";

export default function AdministrativeCoordinatorDashboard({
    role,
    reference,
    resultados,
}) {
    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton
                        label="Cobranças"
                        path="dashboard.charges"
                        active={reference === "charges"}
                    />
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
                        path="dashboard.team"
                        active={reference === "team"}
                    />
                    <NavButton
                        label="Analise"
                        path="dashboard.analyse"
                        active={reference === "analyse"}
                    />
                </div>
            </div>

            {reference === "analyse" && (
                <AnalyseDashboard resultados={resultados} />
            )}
            {reference === "team" && <TeamDashboard resultados={resultados} />}
            {reference === "leads" && (
                <LeadsDashboard resultados={resultados} />
            )}
            {reference === "contracts" && (
                <ContractsDashboard resultados={resultados} />
            )}
            {reference === "charges" && (
                <ChargesPanel resultados={resultados} />
            )}
        </>
    );
}
