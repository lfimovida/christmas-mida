import AnalyseDashboard from "@/Components/Dashboard/Analyze";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { useForm } from "@inertiajs/react";
import NavButton from "@/Components/Dashboard/NavButton";

export default function ConsultantDashboard({ auth, reference, resultados }) {

    const { get } = useForm();

    const nextDash = (ref) => {
        if (ref !== reference) {
            get(ref);
        }
    }; 

    return (
        <DashboardLayout auth={auth}>
            <div className="flex justify-end">
                <NavButton nextDash={nextDash} label="Contratos" path="/dashboard/contracts" active={reference === 'contracts'} />
                <NavButton nextDash={nextDash} label="Leads" path="/dashboard/leads" active={reference === 'leads'} />
                <NavButton nextDash={nextDash} label="Análise" path="/dashboard/analyse" active={reference === 'analyse'} />
                <NavButton nextDash={nextDash} label="Pessoal" path="/dashboard" active={reference === 'people'} />
            </div>

            {reference === "people" && <PersonalDashboard />}
            {reference === "analyse" && <AnalyseDashboard resultados={resultados} />}
        </DashboardLayout>
    );
}
