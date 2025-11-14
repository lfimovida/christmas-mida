import { useForm } from "@inertiajs/react";
import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";

export default function ConsultantDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex justify-end">
                <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
        </>
    );
}
