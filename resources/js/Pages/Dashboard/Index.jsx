import DashboardLayout from "@/Layouts/DashboardLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import TeamDirectorDashboard from "@/Components/Dashboard/TeamDirectorDashboard";

export default function Dashboard({ auth, role, reference, resultados }) {

    return (
        <DashboardLayout auth={auth}>
            <p>{role}</p>
            {role === 'Consultant' && (
                <ConsultantDashboard role={role} reference={reference} resultados={resultados} />
            )}
            {role === 'TeamDirector' && (
                <TeamDirectorDashboard role={role} reference={reference} resultados={resultados} />
            )}
        </DashboardLayout>
    );
}
