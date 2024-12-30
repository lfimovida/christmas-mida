import NavButton from "@/Components/Dashboard/NavButton";
import TeamDashboard from "@/Components/Dashboard/Team";
import AllDashboard from "./AllDashboard";

export default function JuniorDistrictDirectorDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex justify-end">
                <NavButton label="Equipa" path="/dashboard/team" active={reference === 'team'} />
                <NavButton label="Todos" path="/dashboard" active={reference === 'people'} />
            </div>

            {reference === "people" && <AllDashboard resultados={resultados} />}
            {reference === "team" && <TeamDashboard />}
        </>
    );
}
