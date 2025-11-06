import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";

export default function TeamDirectorDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex justify-end">
                <NavButton label="Equipa" path="dashboard.team" active={reference === 'team'} />
                <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "team" && <TeamDashboard />}
        </>
    );
}
