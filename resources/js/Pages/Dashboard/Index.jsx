import DashboardLayout from "@/Layouts/DashboardLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import TeamDirectorDashboard from "@/Components/Dashboard/TeamDirectorDashboard";
import CoordinatorDashboard from "@/Components/Dashboard/CoordinatorDashboard";
import AdministrativeCoordinatorDashboard from "@/Components/Dashboard/AdministrativeCoordinator";

export default function Dashboard({ auth, role, reference, resultados }) {

    return (
        <DashboardLayout auth={auth}>
            <p>{role}</p>
            {role === 'Consultant' && (
                <ConsultantDashboard role={role} reference={reference} resultados={resultados} />
            )}

            {role === 'TeamDirector' || role === 'JuniorDistrictDirector' && (
                <TeamDirectorDashboard role={role} reference={reference} resultados={resultados} />
            )}

            {role === 'Coordinator' || role === 'NationalCoordinator' && (
                <CoordinatorDashboard role={role} reference={reference} resultados={resultados} />
            )}

            {role === 'AdministrativeCoordinator' && (
                <AdministrativeCoordinatorDashboard role={role} reference={reference} resultados={resultados} />
            )}
        </DashboardLayout>
    );
}
