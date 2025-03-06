import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import AnalisePerformancePessoal from "@/Components/AnalisePerformance/AnalisePerformancePessoal";
import NavButton from "@/Components/Dashboard/NavButton";

export default function AnalisePerfromanceConsultant({ auth, reference }) {
    return (
        <AnalisePerformanceLayout auth={auth} news={true}>

            <div className="flex justify-end">
            <NavButton label="Equipa" path="analise.performance-team" active={reference === 'team'} />
                <NavButton label="Pessoal" path="analise.performance" active={reference === 'personal'} />
            </div>

            <AnalisePerformancePessoal team={reference === 'team'} />
        </AnalisePerformanceLayout>
    );
}
