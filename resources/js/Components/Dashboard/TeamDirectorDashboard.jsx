import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";

export default function TeamDirectorDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Equipa" path="dashboard.team" active={reference === 'team'} />
                    <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
                </div>
            </div>

            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "team" && <TeamDashboard resultados={resultados} />}
        </>
    );
}
