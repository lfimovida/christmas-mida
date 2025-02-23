import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";

export default function AnalisePerfromanceConsultor({ auth, role, reference, resultados }) {
    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            <ConsultantDashboard
                role={role}
                reference={reference}
                resultados={resultados}
            />
        </AnalisePerformanceLayout>
    );
}
