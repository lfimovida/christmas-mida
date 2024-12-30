import DashboardLayout from "@/Layouts/DashboardLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import TeamDirectorDashboard from "@/Components/Dashboard/TeamDirectorDashboard";
import CoordinatorDashboard from "@/Components/Dashboard/CoordinatorDashboard";
import AdministrativeCoordinatorDashboard from "@/Components/Dashboard/AdministrativeCoordinator";
import FinancialDirectorDashboard from "@/Components/Dashboard/FinancialDirectorDashboard";
import JuniorDistrictDirectorDashboard from "@/Components/Dashboard/JuniorDistrictDirectorDashboard";
import CoordinatorNationalDashboard from "@/Components/Dashboard/CoordinatorNationalDashboard";
import MarketingDashboard from "@/Components/Dashboard/MarketingDashboard";

export default function Dashboard({ auth, role, reference, resultados }) {
    return (
        <DashboardLayout auth={auth} news={false}>
            {role === "Consultant" && (
                <ConsultantDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "TeamDirector" && (
                <TeamDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "JuniorDistrictDirector" && (
                <JuniorDistrictDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "Coordinator" && (
                <CoordinatorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role === "NationalCoordinator" && (
                <CoordinatorNationalDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role === "AdministrativeCoordinator" && (
                <AdministrativeCoordinatorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}

            {role === "FinancialDirector" && (
                <FinancialDirectorDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
            {role == "MarketingDirector" && (
                <MarketingDashboard
                    role={role}
                    reference={reference}
                    resultados={resultados}
                />
            )}
        </DashboardLayout>
    );
}
