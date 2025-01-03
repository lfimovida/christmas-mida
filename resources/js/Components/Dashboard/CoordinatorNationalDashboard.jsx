import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";

export default function CoordinatorNationalDashboard({
    role,
    reference,
    resultados,
}) {
    return (
        <>
            <div className="flex justify-end">
                <NavButton
                    label="C's"
                    route="dashboard.cs"
                    active={reference === "cs"}
                />
                <NavButton
                    label="DE's"
                    route="dashboard.des"
                    active={reference === "des"}
                />
                <NavButton
                    label="DDJ's"
                    route="dashboard.ddjs"
                    active={reference === "ddjs"}
                />
                <NavButton
                    label="Todos"
                    route="dashboard"
                    active={reference === "people"}
                />
            </div>

            {/* {reference === "team" && <TeamDashboard />} */}
            <TeamDashboard />
        </>
    );
}
