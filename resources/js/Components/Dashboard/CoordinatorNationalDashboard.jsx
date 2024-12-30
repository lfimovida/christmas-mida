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
                    path="/dashboard/cs"
                    active={reference === "cs"}
                />
                <NavButton
                    label="DE's"
                    path="/dashboard/des"
                    active={reference === "des"}
                />
                <NavButton
                    label="DDJ's"
                    path="/dashboard/ddjs"
                    active={reference === "ddjs"}
                />
                <NavButton
                    label="Todos"
                    path="/dashboard"
                    active={reference === "people"}
                />
            </div>

            {/* {reference === "team" && <TeamDashboard />} */}
            <TeamDashboard />
        </>
    );
}
