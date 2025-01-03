import NavButton from "@/Components/Dashboard/NavButton";
import AnalyseDashboard from "./Analyze";
import { useForm } from "@inertiajs/react";
import TeamDashboard from "./Team";
import LeadsDashboard from "./Leads";
import ContractsDashboard from "./Contracts";
import { use, useEffect } from "react";
import ChargesPanel from "./ChargesPanel";

export default function AdministrativeCoordinatorDashboard({
    role,
    reference,
    resultados,
}) {
    const { get } = useForm();

    useEffect(() => {
        if (reference === "people") {
            return get("/dashboard/analyse");
        }
    }, [reference]);

    return (
        <>
            <div className="flex justify-end">
                <NavButton
                    label="Cobranças"
                    path="/dashboard/charges"
                    active={reference === "charges"}
                />
                <NavButton
                    label="Contratos"
                    path="/dashboard/contracts"
                    active={reference === "contracts"}
                />
                <NavButton
                    label="Leads"
                    path="/dashboard/leads"
                    active={reference === "leads"}
                />
                <NavButton
                    label="Produção"
                    path="/dashboard/team"
                    active={reference === "team"}
                />
                <NavButton
                    label="Analise"
                    path="/dashboard/analyse"
                    active={reference === "analyse"}
                />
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
