import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";

export default function NationalCoordinatorDashboard({
    role,
    reference,
    resultados,
}) {
    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton
                        label="C's"
                        path="dashboard.cs"
                        active={reference === "cs"}
                    />
                    <NavButton
                        label="DE's"
                        path="dashboard.des"
                        active={reference === "des"}
                    />
                    <NavButton
                        label="DDJ's"
                        path="dashboard.ddjs"
                        active={reference === "ddjs"}
                    />
                    <NavButton
                        label="Pessoal"
                        path="dashboard"
                        active={reference === "people"}
                    />
                </div>
            </div>

            {/*
             * The "dashboard" route builds the personal payload, so its tab has
             * to render the personal component. It was labelled "Todos" and fell
             * through to the team component below, which promised the whole
             * structure and was handed one person's numbers.
             */}
            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference !== "people" && <TeamDashboard resultados={resultados} />}
        </>
    );
}
