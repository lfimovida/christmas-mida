import { useForm } from "@inertiajs/react";
import NavButton from "@/Components/Dashboard/NavButton";
import ChargesNavButton from "@/Components/Dashboard/ChargesNavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import LeadsDashboard from "@/Components/Dashboard/Leads";
import CollectionsPanel from "@/Components/Dashboard/CollectionsPanel";

export default function ConsultantDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
                    <NavButton label="Leads" path="dashboard.leads" active={reference === 'leads'} />
                    <ChargesNavButton active={reference === 'charges'} />
                </div>
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "leads" && <LeadsDashboard resultados={resultados} />}
            {reference === "charges" && <CollectionsPanel resultados={resultados} />}
        </>
    );
}
